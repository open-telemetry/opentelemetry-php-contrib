<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function array_key_last;
use function array_pop;
use function array_slice;
use function in_array;
use function is_string;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use ReflectionClass;
use ReflectionMethod;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use Throwable;
use WeakMap;

/**
 * Instruments a client that has the API of the phpredis extension. phpredis's `Redis` is one, and
 * other clients are written to be used in its place.
 *
 * Such a client has a method per command, and no method that every command goes through, so each
 * command method is hooked. The methods are read from the class, so a command a newer version adds
 * is covered without a change here.
 *
 * After `multi()` or `pipeline()`, a command method only queues its command, and `exec()` sends
 * them. Those commands are reported as one batch, on `exec()`.
 *
 * A subclass names the client and its class, and reads the three things this class needs from a client.
 */
abstract class PhpRedisApiInstrumentation implements Instrumentation
{
    /**
     * The modes `getMode()` reports. Clients with this API use phpredis's values.
     */
    protected const ATOMIC = 0;
    protected const MULTI = 1;
    protected const PIPELINE = 2;

    /**
     * Methods that are not commands: they configure the client, report its state, or open and
     * close the connection. Lower case.
     */
    private const NOT_COMMANDS = [
        'clearlasterror', 'cleartransferredbytes', 'close', 'connect', 'getauth', 'getdbnum', 'gethost',
        'getlasterror', 'getmode', 'getoption', 'getpersistentid', 'getport', 'getreadtimeout', 'gettimeout',
        'gettransferredbytes', 'isconnected', 'open', 'pconnect', 'popen', 'servername', 'serverversion',
        'setoption',
        // These switch the client to queueing, or act on the queue, and are handled apart.
        'multi', 'pipeline', 'exec', 'discard',
        // These block for as long as the subscription lasts.
        'subscribe', 'psubscribe', 'ssubscribe',
    ];

    /**
     * Methods that are not named after the command they send. Lower case.
     *
     * Most are the aliases phpredis 5 has and phpredis 6 removed. `zInter()` and `zUnion()` are
     * left out: in phpredis 5 they send `ZINTERSTORE` and `ZUNIONSTORE`, and since phpredis 6 the
     * commands they are named after.
     */
    private const COMMAND_OF_METHOD = [
        'delete' => 'DEL',
        'evaluate' => 'EVAL',
        'evaluatesha' => 'EVALSHA',
        'getkeys' => 'KEYS',
        'getmultiple' => 'MGET',
        'getwithmeta' => 'GET',
        'hgetwithmeta' => 'HGET',
        'lget' => 'LINDEX',
        'lgetrange' => 'LRANGE',
        'listtrim' => 'LTRIM',
        'lremove' => 'LREM',
        'lsize' => 'LLEN',
        'renamekey' => 'RENAME',
        'saddarray' => 'SADD',
        'scontains' => 'SISMEMBER',
        'sendecho' => 'ECHO',
        'settimeout' => 'EXPIRE',
        'sgetmembers' => 'SMEMBERS',
        'sortasc' => 'SORT',
        'sortascalpha' => 'SORT',
        'sortdesc' => 'SORT',
        'sortdescalpha' => 'SORT',
        'sremove' => 'SREM',
        'ssize' => 'SCARD',
        'substr' => 'GETRANGE',
        'zdelete' => 'ZREM',
        'zdeleterangebyrank' => 'ZREMRANGEBYRANK',
        'zdeleterangebyscore' => 'ZREMRANGEBYSCORE',
        'zremove' => 'ZREM',
        'zremoverangebyscore' => 'ZREMRANGEBYSCORE',
        'zreverserange' => 'ZREVRANGE',
        'zsize' => 'ZCARD',
    ];

    /**
     * Commands the client sends at once, even after `multi()` or `pipeline()`.
     */
    private const NEVER_QUEUED = ['RESET'];

    /**
     * What each call that is running does, innermost last. A client can be called from within one
     * of its own calls: with a PHP serializer, `set()` serializes an object, whose `__serialize()`
     * can use the client. Each call ends with its own entry, and not with that of the call around it.
     *
     * An entry is null for a call that neither reports nor queues anything.
     *
     * @var WeakMap<object, list<QueuedCall|ReportedCall|null>>
     */
    private WeakMap $calls;

    /** @var WeakMap<object, BatchBuilder> the commands queued since multi() or pipeline() */
    private WeakMap $queued;

    /** @psalm-suppress PossiblyUnusedMethod SPI creates the instrumentations. */
    public function __construct()
    {
        $this->calls = new WeakMap();
        $this->queued = new WeakMap();
    }

    /**
     * What the client is called in configuration, where it can be disabled by this name. Lower case.
     */
    abstract protected function name(): string;

    /**
     * The class of the client.
     *
     * @return class-string
     */
    abstract protected function clientClass(): string;

    /**
     * What the client's `getMode()` returns: one of the mode constants of this class.
     */
    abstract protected function mode(object $client): int;

    /**
     * What the client's `getLastError()` returns: the last error Redis replied with, until it is cleared.
     */
    abstract protected function lastError(object $client): ?string;

    /**
     * The server and database the client is connected to, or null when it is not connected.
     *
     * This is read before a command is sent, and must not connect the client. A client that
     * connects when it sends its first command can do so when it is asked for its host.
     */
    abstract protected function endpoint(object $client): ?Endpoint;

    /**
     * Methods of the client that are not commands, besides those of phpredis. Lower case.
     *
     * @return list<string>
     */
    protected function notCommands(): array
    {
        return [];
    }

    /**
     * The command a method sends. A subclass overrides this for methods that are not named after
     * their command.
     *
     * @param string $method the method's name, in lower case
     */
    protected function commandOf(string $method): string
    {
        return self::COMMAND_OF_METHOD[$method] ?? $method;
    }

    /** @psalm-suppress ArgumentTypeCoercion,InvalidArgument The hooks are given the client they are registered for. */
    #[\Override]
    public function register(HookManagerInterface $hookManager, ConfigProperties $configuration, Context $context): void
    {
        $tracer = RedisTracer::create($this->name(), $configuration, $context);
        if ($tracer === null) {
            return;
        }

        $class = $this->clientClass();

        /** @psalm-suppress UnusedClosureParam */
        $start = function (object $client, Operation $operation, string $class, string $function, ?string $filename, ?int $lineno, bool $clearsQueue = false) use ($tracer): void {
            $endpoint = $this->read(fn (): ?Endpoint => $this->endpoint($client));
            $scope = $tracer->start($operation, $endpoint, $class . '::' . $function, $filename, $lineno);
            // Null when a client built on this one is already reporting the operation.
            if ($scope === null) {
                $this->push($client, null);

                return;
            }

            // Nothing is read from the client for a span that is not recorded.
            $recording = $tracer->isRecording($scope);
            $errorBefore = $recording ? $this->read(fn (): ?string => $this->lastError($client)) : null;
            $this->push($client, new ReportedCall($scope, $recording, $errorBefore, $endpoint !== null, $clearsQueue));
        };

        /** @psalm-suppress UnusedClosureParam */
        $postHook = function (object $client, array $params, mixed $result, ?Throwable $exception) use ($tracer): void {
            $call = $this->pop($client);
            if ($call === null) {
                return;
            }
            // The client returns false, or throws, for a command it does not queue.
            $failed = $exception !== null || $result === false;

            if ($call instanceof QueuedCall) {
                if (!$failed) {
                    ($this->queued[$client] ??= new BatchBuilder())->add($call->name, $call->arguments);
                }

                return;
            }

            if ($call->clearsQueue && !$failed) {
                unset($this->queued[$client]);
            }
            if (!$call->recording) {
                $tracer->end($call->scope);

                return;
            }

            // The client returns false for an error Redis replies with, and keeps the reply. The
            // reply stays until it is cleared, so only one this command produced counts.
            $error = $exception === null ? $this->read(fn (): ?string => $this->lastError($client)) : null;
            // A client that connected to send this command knows its server now.
            $endpoint = $call->endpointKnown ? null : $this->read(fn (): ?Endpoint => $this->endpoint($client));
            $tracer->end($call->scope, $exception, $error !== $call->errorBefore ? $error : null, $endpoint);
        };

        foreach ($this->commandMethods($class) as $method => $commandName) {
            $hookManager->hook(
                $class,
                $method,
                preHook: function (object $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($start, $commandName): void {
                    // rawCommand() takes the command as its first argument.
                    $name = $commandName ?? (is_string($params[0] ?? null) ? $params[0] : '');
                    $arguments = $commandName === null ? array_slice($params, 1) : $params;
                    $neverQueued = in_array(strtoupper($name), self::NEVER_QUEUED, true);

                    if ($this->currentMode($client) === self::ATOMIC) {
                        $this->dropAbandoned($client);
                    } elseif (!$neverQueued) {
                        // A subclass that overrides a command method and calls the parent's runs
                        // this hook for both, and the client queues the command once.
                        $outer = $this->innermost($client);
                        $repeated = $outer instanceof QueuedCall && $outer->class !== $class && $outer->name === $name;

                        // Added to the queue when the call ends, if the client did queue it. Only
                        // the first commands of a batch are rendered, so nothing is rendered here.
                        $this->push($client, $repeated ? null : new QueuedCall($name, $arguments, $class));

                        return;
                    }

                    // RESET also ends a transaction, and drops what was queued for it.
                    $start($client, new Command($name, $arguments), $class, $function, $filename, $lineno, $neverQueued);
                },
                postHook: $postHook,
            );
        }

        foreach (['multi', 'pipeline'] as $method) {
            /** @psalm-suppress UnusedClosureParam */
            $hookManager->hook(
                $class,
                $method,
                preHook: function (object $client): void {
                    // A client that is already queueing keeps what it has queued, and adds to it.
                    if ($this->currentMode($client) === self::ATOMIC) {
                        $this->dropAbandoned($client);
                    }
                },
            );
        }

        $hookManager->hook(
            $class,
            'exec',
            preHook: function (object $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($start): void {
                $queued = $this->queued[$client] ?? new BatchBuilder();
                unset($this->queued[$client]);

                $operation = match ($this->currentMode($client)) {
                    self::PIPELINE => $queued->build(Batch::PIPELINE),
                    self::MULTI => $queued->build(Batch::MULTI),
                    default => new Command('EXEC'),
                };

                $start($client, $operation, $class, $function, $filename, $lineno);
            },
            postHook: $postHook,
        );

        $hookManager->hook(
            $class,
            'discard',
            preHook: function (object $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($start): void {
                unset($this->queued[$client]);

                $start($client, new Command('DISCARD'), $class, $function, $filename, $lineno);
            },
            postHook: $postHook,
        );
    }

    /**
     * Drops the commands of a batch that was never sent. A client that is not queueing has none:
     * closing the connection, or losing it, puts the client back in that mode, and the commands it
     * had queued are gone without `exec()` or `discard()`.
     */
    private function dropAbandoned(object $client): void
    {
        unset($this->queued[$client]);
    }

    private function innermost(object $client): QueuedCall|ReportedCall|null
    {
        $calls = $this->calls[$client] ?? [];
        while ($calls !== [] && $calls[array_key_last($calls)] === null) {
            array_pop($calls);
        }

        return $calls === [] ? null : $calls[array_key_last($calls)];
    }

    private function push(object $client, QueuedCall|ReportedCall|null $call): void
    {
        // Appended in place: reading the calls out first would copy them.
        $this->calls[$client] ??= [];
        $this->calls[$client][] = $call;
    }

    private function pop(object $client): QueuedCall|ReportedCall|null
    {
        $calls = $this->calls[$client] ?? [];
        $call = array_pop($calls);
        if ($calls === []) {
            unset($this->calls[$client]);
        } else {
            $this->calls[$client] = $calls;
        }

        return $call;
    }

    /**
     * The command methods of the installed client, each with the command it sends. The command is
     * null for rawCommand(), which is told its command when it is called.
     *
     * @param class-string $class
     * @return array<string, ?string>
     */
    private function commandMethods(string $class): array
    {
        $notCommands = [...self::NOT_COMMANDS, ...$this->notCommands()];

        $methods = [];
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = strtolower($method->getName());
            if ($method->isStatic() || str_starts_with($name, '_') || in_array($name, $notCommands, true)) {
                continue;
            }

            $methods[$method->getName()] = $name === 'rawcommand' ? null : $this->commandOf($name);
        }

        return $methods;
    }

    private function currentMode(object $client): int
    {
        return $this->read(fn (): int => $this->mode($client)) ?? self::ATOMIC;
    }

    /**
     * A client that is not connected can throw when it is asked about its connection.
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
}
