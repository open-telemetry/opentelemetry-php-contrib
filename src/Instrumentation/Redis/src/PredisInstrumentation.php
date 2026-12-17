<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use Closure;
use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use Nevay\SPI\ServiceProviderDependency\PackageDependency;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use Predis\Client;
use Predis\ClientInterface;
use Predis\Command\CommandInterface;
use Predis\Connection\AggregateConnectionInterface;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\RelayConnection;
use Predis\Pipeline\Atomic;
use Predis\Pipeline\Pipeline;
use Predis\Response\ErrorInterface;
use Predis\Response\ServerException;
use Predis\Transaction\MultiExec;
use Relay\Relay;
use Throwable;
use WeakMap;

/**
 * Instruments Predis.
 *
 * A command a client is asked for goes through `Client::executeCommand()`, so one hook covers
 * them. A pipeline writes its commands to the connection itself, in `executePipeline()`, and is
 * reported as one batch.
 *
 * A transaction, `Client::transaction()`, sends its commands as they are queued, without going
 * through the client. It is reported as one batch, on `MultiExec::execute()`. Given a callback,
 * `execute()` runs it, so the span covers the commands being queued and is described once they are
 * known. Without one, the commands are queued before `execute()`, and the span covers `EXEC`.
 *
 * `Client::executeRaw()` also writes to the connection itself, and is not reported yet.
 *
 * SPI only loads this class when Predis is installed, with `ext-opentelemetry`.
 */
#[ExtensionDependency('opentelemetry', '^1.0')]
#[PackageDependency('predis/predis', '^2.2 || ^3.0')]
final class PredisInstrumentation implements Instrumentation
{
    /**
     * What the client is called in configuration, where it can be disabled by this name.
     */
    public const NAME = 'predis';

    /**
     * What each call that is running does, innermost last: the scope of its span, its connection,
     * and the database each `SELECT` among its commands selects, by the position of the command.
     * A call that is not reported has a null scope, so that its end is not taken for the end of
     * the call around it: Predis calls `executeCommand()` from within itself, to send `EVAL` when
     * Redis does not know a script.
     *
     * @var WeakMap<object, list<array{?ContextStorageScopeInterface, ?object, array<int, string>, int}>>
     */
    private WeakMap $calls;

    /**
     * The database each connection last selected with `SELECT`. The parameters of a connection
     * only have the one it selects on connecting.
     *
     * @var WeakMap<object, string>
     */
    private WeakMap $selected;

    /**
     * The client of each transaction. A transaction does not give its client away.
     *
     * @var WeakMap<object, ClientInterface>
     */
    private WeakMap $clients;

    /**
     * The commands each transaction has queued, the database each `SELECT` among them selects, by
     * the position of the command, and whether the transaction is done with them: it then starts
     * over with the next command it queues.
     *
     * @var WeakMap<object, array{BatchBuilder, array<int, string>, bool}>
     */
    private WeakMap $queued;

    public function __construct()
    {
        $this->calls = new WeakMap();
        $this->selected = new WeakMap();
        $this->clients = new WeakMap();
        $this->queued = new WeakMap();
    }

    /** @psalm-suppress ArgumentTypeCoercion,InvalidArgument The hooks declare the class they are registered for. */
    #[\Override]
    public function register(HookManagerInterface $hookManager, ConfigProperties $configuration, Context $context): void
    {
        $tracer = RedisTracer::create(self::NAME, $configuration, $context);
        if ($tracer === null) {
            return;
        }

        /** @psalm-suppress UnusedClosureParam */
        $postHook = function (mixed $client, array $params, mixed $response, ?Throwable $exception) use ($tracer): void {
            if (!is_object($client)) {
                return;
            }
            /** @var list<array{?ContextStorageScopeInterface, ?object, array<int, string>, int}> $calls */
            $calls = $this->calls[$client] ?? [];
            [$scope, $connection, $selects] = array_pop($calls) ?? [null, null, [], 0];
            if ($calls === []) {
                unset($this->calls[$client]);
            } else {
                $this->calls[$client] = $calls;
            }

            if ($connection instanceof ConnectionInterface) {
                if ($exception === null) {
                    $database = self::selected($selects, $response);
                    if ($database !== null) {
                        $this->selected[$connection] = $database;
                    }
                } elseif ($this->read(static fn (): bool => $connection->isConnected()) === false) {
                    // A pipeline closes its connection when it throws for an error reply. Predis
                    // connects again for the next command, to the database of the parameters.
                    unset($this->selected[$connection]);
                }
            }

            $tracer->end($scope, $exception, self::error($response));
        };

        $hookManager->hook(
            Client::class,
            'executeCommand',
            preHook: function (Client $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
                $command = $params[0] ?? null;
                if (!$command instanceof CommandInterface) {
                    $this->push($client, null);

                    return;
                }

                $connection = $client->getConnection();
                $arguments = $command->getArguments();

                $this->push(
                    $client,
                    $tracer->start(
                        $client,
                        new Command($command->getId(), $arguments),
                        $this->endpoint($connection),
                        $class . '::' . $function,
                        $filename,
                        $lineno,
                        self::sendsThrough($connection),
                    ),
                    $connection,
                    self::selects($command->getId(), $arguments, []),
                );
            },
            postHook: $postHook,
        );

        $hookManager->hook(
            Pipeline::class,
            'executePipeline',
            preHook: function (Pipeline $pipeline, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
                $connection = $params[0] ?? null;
                $queued = $params[1] ?? null;
                if (!is_iterable($queued)) {
                    $this->push($pipeline, null);

                    return;
                }

                $commands = new BatchBuilder();
                $selects = [];
                $position = 0;
                foreach ($queued as $command) {
                    if ($command instanceof CommandInterface) {
                        $arguments = $command->getArguments();
                        $commands->add($command->getId(), $arguments);
                        $selects = self::selects($command->getId(), $arguments, $selects, $position);
                    }
                    $position++;
                }
                // An atomic pipeline wraps its commands in MULTI and EXEC.
                $type = $pipeline instanceof Atomic ? Batch::MULTI : Batch::PIPELINE;
                $connection = $connection instanceof ConnectionInterface ? $connection : null;
                $client = $this->read(static fn (): mixed => $pipeline->getClient());
                $client = $client instanceof ClientInterface ? $client : $pipeline;

                $this->push(
                    $pipeline,
                    $tracer->start(
                        $client,
                        $commands->build($type),
                        $connection === null ? null : $this->endpoint($connection),
                        $class . '::' . $function,
                        $filename,
                        $lineno,
                        self::sendsThrough($connection),
                    ),
                    $connection,
                    $selects,
                );
            },
            postHook: $postHook,
        );

        $this->registerTransaction($hookManager, $tracer, $postHook);
    }

    /**
     * @param Closure(mixed, array, mixed, ?Throwable): void $end the post-hook that ends a call
     *
     * @psalm-suppress ArgumentTypeCoercion,InvalidArgument The hooks declare the class they are registered for.
     */
    private function registerTransaction(HookManagerInterface $hookManager, RedisTracer $tracer, Closure $end): void
    {
        /** @psalm-suppress UnusedClosureParam */
        $hookManager->hook(
            MultiExec::class,
            '__construct',
            preHook: function (MultiExec $transaction, array $params): void {
                $client = $params[0] ?? null;
                if ($client instanceof ClientInterface) {
                    $this->clients[$transaction] = $client;
                }
            },
        );

        /** @psalm-suppress UnusedClosureParam */
        $hookManager->hook(
            MultiExec::class,
            'executeCommand',
            postHook: function (MultiExec $transaction, array $params, mixed $response, ?Throwable $exception): void {
                $command = $params[0] ?? null;
                // The transaction returns itself for a command Redis queued. A command it sent
                // at once, before MULTI, gets its own response.
                if ($exception !== null || $response !== $transaction || !$command instanceof CommandInterface) {
                    return;
                }

                [$commands, $selects, $done] = $this->queued[$transaction] ?? [new BatchBuilder(), [], false];
                if ($done) {
                    [$commands, $selects] = [new BatchBuilder(), []];
                }
                $arguments = $command->getArguments();
                $selects = self::selects($command->getId(), $arguments, $selects, $commands->size());
                $commands->add($command->getId(), $arguments);
                $this->queued[$transaction] = [$commands, $selects, false];
            },
        );

        // The transaction resets itself when it has sent its commands, and before it runs its
        // callback again for a transaction Redis aborted. What it had queued is kept until then
        // for the span, which ends after the reset.
        $hookManager->hook(
            MultiExec::class,
            'reset',
            postHook: function (MultiExec $transaction): void {
                if (isset($this->queued[$transaction])) {
                    [$commands, $selects] = $this->queued[$transaction];
                    $this->queued[$transaction] = [$commands, $selects, true];
                }
            },
        );

        /** @psalm-suppress UnusedClosureParam */
        $hookManager->hook(
            MultiExec::class,
            'discard',
            postHook: function (MultiExec $transaction): void {
                unset($this->queued[$transaction]);
            },
        );

        /** @psalm-suppress UnusedClosureParam */
        $hookManager->hook(
            MultiExec::class,
            'execute',
            preHook: function (MultiExec $transaction, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
                $connection = $this->read(fn (): mixed => ($this->clients[$transaction] ?? null)?->getConnection());
                $connection = $connection instanceof ConnectionInterface ? $connection : null;
                [$commands] = $this->queued[$transaction] ?? [new BatchBuilder(), [], false];

                $this->push(
                    $transaction,
                    $tracer->start(
                        $this->clients[$transaction] ?? $transaction,
                        $commands->build(Batch::MULTI),
                        $connection === null ? null : $this->endpoint($connection),
                        $class . '::' . $function,
                        $filename,
                        $lineno,
                        self::sendsThrough($connection),
                    ),
                    $connection,
                    [],
                    $commands->size(),
                );
            },
            postHook: function (MultiExec $transaction, array $params, mixed $response, ?Throwable $exception) use ($tracer, $end): void {
                [$commands, $selects] = $this->queued[$transaction] ?? [new BatchBuilder(), [], false];
                unset($this->queued[$transaction]);

                /** @var list<array{?ContextStorageScopeInterface, ?object, array<int, string>, int}> $calls */
                $calls = $this->calls[$transaction] ?? [];
                $last = array_key_last($calls);
                if ($last !== null) {
                    // The commands a callback queued were not known when the span started.
                    if ($commands->size() !== $calls[$last][3]) {
                        $tracer->describe($calls[$last][0], $commands->build(Batch::MULTI));
                    }
                    $calls[$last][2] = $selects;
                    $this->calls[$transaction] = $calls;

                    // Redis ran every command, and the transaction throws for the first error
                    // among their replies. A SELECT with a database Redis has does not fail.
                    $connection = $calls[$last][1];
                    if ($exception instanceof ServerException && $connection !== null && $selects !== []) {
                        $this->selected[$connection] = $selects[array_key_last($selects)];
                    }
                }

                $end($transaction, $params, $response, $exception);
            },
        );
    }

    /**
     * The clients a connection sends its commands through, whose hooks see them as well.
     *
     * A connection to several servers does not say which of them use Relay, so every Relay client
     * is taken to belong to it.
     *
     * @return list<object|class-string>
     */
    private static function sendsThrough(?ConnectionInterface $connection): array
    {
        if ($connection instanceof RelayConnection) {
            return [$connection->getClient()];
        }
        if ($connection instanceof AggregateConnectionInterface) {
            return [Relay::class];
        }

        return [];
    }

    /**
     * A client can throw when it is asked for its connection.
     *
     * @template T
     * @param callable(): T $read
     * @return T|null
     */
    private function read(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<int, string> $selects the database each `SELECT` of the call selects, by the position of the command
     * @param int $queued how many commands the call knew of when it started
     */
    private function push(object $client, ?ContextStorageScopeInterface $scope, ?object $connection = null, array $selects = [], int $queued = 0): void
    {
        /** @var list<array{?ContextStorageScopeInterface, ?object, array<int, string>, int}> $calls */
        $calls = $this->calls[$client] ?? [];
        $calls[] = [$scope, $connection, $selects, $queued];
        $this->calls[$client] = $calls;
    }

    /**
     * Notes the database a command leaves the connection on: the one a `SELECT` selects, and the
     * first for a `RESET`. Predis has no method for `RESET`, which can still be sent as a raw command.
     *
     * @param array<array-key, mixed> $arguments
     * @param array<int, string> $selects the databases noted for the commands before this one
     * @param int $position where the command is among those sent with it
     * @return array<int, string>
     */
    private static function selects(string $command, array $arguments, array $selects, int $position = 0): array
    {
        $command = strtoupper($command);
        $database = $arguments[0] ?? null;
        if ($command === 'RESET') {
            $selects[$position] = '0';
        } elseif ($command === 'SELECT' && is_scalar($database)) {
            $selects[$position] = (string) $database;
        }

        return $selects;
    }

    /**
     * The database a call leaves the connection on, or null when it selected none. A `SELECT`
     * that Redis replied to with an error selected nothing, whatever the other commands did.
     *
     * @param array<int, string> $selects
     * @param mixed $response the response of a command, or those of a pipeline or a transaction
     */
    private static function selected(array $selects, mixed $response): ?string
    {
        $responses = is_array($response) ? $response : [$response];

        $database = null;
        foreach ($selects as $position => $each) {
            if (!($responses[$position] ?? null) instanceof ErrorInterface) {
                $database = $each;
            }
        }

        return $database;
    }

    /**
     * With the `exceptions` option off, Predis returns the error Redis replied with: in place of a
     * command's response, and among the responses of a pipeline. A pipeline is reported with the
     * first of its errors.
     */
    private static function error(mixed $response): ?string
    {
        if ($response instanceof ErrorInterface) {
            return $response->getMessage();
        }
        if (is_array($response)) {
            foreach ($response as $each) {
                if ($each instanceof ErrorInterface) {
                    return $each->getMessage();
                }
            }
        }

        return null;
    }

    /**
     * A connection to one server knows its parameters. A cluster or a replication set does not have
     * one server to report.
     */
    private function endpoint(ConnectionInterface $connection): ?Endpoint
    {
        if (!$connection instanceof NodeConnectionInterface) {
            return null;
        }

        try {
            $parameters = $connection->getParameters()->toArray();
            $isSocket = ($parameters['scheme'] ?? null) === 'unix';
            $address = $isSocket ? ($parameters['path'] ?? null) : ($parameters['host'] ?? null);
            $port = $isSocket ? null : ($parameters['port'] ?? null);
            // The database of the parameters is the one selected on connecting, and is used until
            // the application selects another. Without either, the database is not reported.
            $database = $this->selected[$connection] ?? $parameters['database'] ?? null;

            return new Endpoint(
                is_scalar($address) ? (string) $address : null,
                is_numeric($port) ? (int) $port : null,
                is_scalar($database) ? (string) $database : null,
            );
        } catch (Throwable) {
            return null;
        }
    }
}
