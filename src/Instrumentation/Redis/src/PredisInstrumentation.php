<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use Nevay\SPI\ServiceProviderDependency\PackageDependency;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Pipeline\Atomic;
use Predis\Pipeline\Pipeline;
use Predis\Response\ErrorInterface;
use Throwable;
use WeakMap;

/**
 * Instruments Predis.
 *
 * A command a client is asked for goes through `Client::executeCommand()`, so one hook covers
 * them. A pipeline writes its commands to the connection itself, in `executePipeline()`, and is
 * reported as one batch.
 *
 * `Client::transaction()` and `Client::executeRaw()` also write to the connection themselves, and
 * are not reported yet.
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
     * What each call that is running does, innermost last: the scope of its span, and the database
     * it selects. A call that is not reported has a null scope, so that its end is not taken for
     * the end of the call around it: Predis calls `executeCommand()` from within itself, to send
     * `EVAL` when Redis does not know a script.
     *
     * @var WeakMap<object, list<array{?ContextStorageScopeInterface, ?object, ?string}>>
     */
    private WeakMap $calls;

    /**
     * The database each connection last selected with `SELECT`. The parameters of a connection
     * only have the one it selects on connecting.
     *
     * @var WeakMap<object, string>
     */
    private WeakMap $selected;

    public function __construct()
    {
        $this->calls = new WeakMap();
        $this->selected = new WeakMap();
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
            /** @var list<array{?ContextStorageScopeInterface, ?object, ?string}> $calls */
            $calls = $this->calls[$client] ?? [];
            [$scope, $connection, $database] = array_pop($calls) ?? [null, null, null];
            if ($calls === []) {
                unset($this->calls[$client]);
            } else {
                $this->calls[$client] = $calls;
            }

            $error = self::error($response);
            if ($connection !== null && $database !== null && $exception === null && $error === null) {
                $this->selected[$connection] = $database;
            }

            $tracer->end($scope, $exception, $error);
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
                        new Command($command->getId(), $arguments),
                        $this->endpoint($connection),
                        $class . '::' . $function,
                        $filename,
                        $lineno,
                    ),
                    $connection,
                    self::selects($command->getId(), $arguments),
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
                $database = null;
                foreach ($queued as $command) {
                    if ($command instanceof CommandInterface) {
                        $arguments = $command->getArguments();
                        $commands->add($command->getId(), $arguments);
                        $database = self::selects($command->getId(), $arguments) ?? $database;
                    }
                }
                // An atomic pipeline wraps its commands in MULTI and EXEC.
                $type = $pipeline instanceof Atomic ? Batch::MULTI : Batch::PIPELINE;
                $connection = $connection instanceof ConnectionInterface ? $connection : null;

                $this->push(
                    $pipeline,
                    $tracer->start(
                        $commands->build($type),
                        $connection === null ? null : $this->endpoint($connection),
                        $class . '::' . $function,
                        $filename,
                        $lineno,
                    ),
                    $connection,
                    $database,
                );
            },
            postHook: $postHook,
        );
    }

    private function push(object $client, ?ContextStorageScopeInterface $scope, ?object $connection = null, ?string $database = null): void
    {
        /** @var list<array{?ContextStorageScopeInterface, ?object, ?string}> $calls */
        $calls = $this->calls[$client] ?? [];
        $calls[] = [$scope, $connection, $database];
        $this->calls[$client] = $calls;
    }

    /**
     * The database a command selects, or null for a command that selects none.
     *
     * @param array<array-key, mixed> $arguments
     */
    private static function selects(string $command, array $arguments): ?string
    {
        $database = $arguments[0] ?? null;

        return strtoupper($command) === 'SELECT' && is_scalar($database) ? (string) $database : null;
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
