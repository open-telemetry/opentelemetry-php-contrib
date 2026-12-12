<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function array_slice;
use function in_array;
use function is_string;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use ReflectionClass;
use ReflectionMethod;
use function str_starts_with;
use function strtolower;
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
     */
    private const COMMAND_OF_METHOD = [
        'delete' => 'DEL',
        'getwithmeta' => 'GET',
        'hgetwithmeta' => 'HGET',
        'saddarray' => 'SADD',
        'sortasc' => 'SORT',
        'sortascalpha' => 'SORT',
        'sortdesc' => 'SORT',
        'sortdescalpha' => 'SORT',
    ];

    /** @var WeakMap<object, array{ContextStorageScopeInterface, ?string}> the scope of the running command, and the last error before it */
    private WeakMap $running;

    /** @var WeakMap<object, list<Command>> the commands queued since multi() or pipeline() */
    private WeakMap $queued;

    /** @psalm-suppress PossiblyUnusedMethod SPI creates the instrumentations. */
    public function __construct()
    {
        $this->running = new WeakMap();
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
        $start = function (object $client, Batch|Command $operation, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
            $scope = $tracer->start($operation, $this->read(fn (): ?Endpoint => $this->endpoint($client)), $class . '::' . $function, $filename, $lineno);
            // Null when a client built on this one is already reporting the operation.
            if ($scope !== null) {
                $this->running[$client] = [$scope, $this->read(fn (): ?string => $this->lastError($client))];
            }
        };

        /** @psalm-suppress UnusedClosureParam */
        $postHook = function (object $client, array $params, mixed $result, ?Throwable $exception) use ($tracer): void {
            $running = $this->running[$client] ?? null;
            if ($running === null) {
                return;
            }
            unset($this->running[$client]);
            [$scope, $errorBefore] = $running;

            // The client returns false for an error Redis replies with, and keeps the reply. The
            // reply stays until it is cleared, so only one this command produced counts.
            $error = $exception === null ? $this->read(fn (): ?string => $this->lastError($client)) : null;
            $tracer->end($scope, $exception, $error !== $errorBefore ? $error : null);
        };

        foreach ($this->commandMethods($class) as $method => $commandName) {
            $hookManager->hook(
                $class,
                $method,
                preHook: function (object $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($start, $commandName): void {
                    $command = $commandName === null
                        // rawCommand() takes the command as its first argument.
                        ? new Command(is_string($params[0] ?? null) ? $params[0] : '', array_slice($params, 1))
                        : new Command($commandName, $params);

                    if ($this->currentMode($client) !== self::ATOMIC) {
                        // Appended in place: reading the queue out first would copy it for every command.
                        $this->queued[$client] ??= [];
                        $this->queued[$client][] = $command;

                        return;
                    }

                    $start($client, $command, $class, $function, $filename, $lineno);
                },
                postHook: $postHook,
            );
        }

        $hookManager->hook(
            $class,
            'exec',
            preHook: function (object $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($start): void {
                /** @var list<Command> $queued */
                $queued = $this->queued[$client] ?? [];
                unset($this->queued[$client]);

                $operation = match ($this->currentMode($client)) {
                    self::PIPELINE => new Batch(Batch::PIPELINE, $queued),
                    self::MULTI => new Batch(Batch::MULTI, $queued),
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
