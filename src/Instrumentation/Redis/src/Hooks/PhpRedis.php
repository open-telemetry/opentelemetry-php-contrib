<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis\Hooks;

use function array_slice;
use function in_array;
use function is_string;
use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use OpenTelemetry\Contrib\Instrumentation\Redis\Batch;
use OpenTelemetry\Contrib\Instrumentation\Redis\Command;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Endpoint;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisTracer;
use Redis;
use ReflectionClass;
use ReflectionMethod;
use function str_starts_with;
use function strtolower;
use Throwable;
use WeakMap;

/**
 * Instruments the phpredis extension (`ext-redis`).
 *
 * phpredis has a method per command and no method that every command goes through, so each command
 * method is hooked. The methods are read from the class, so a command a newer phpredis adds is
 * covered without a change here.
 *
 * After `multi()` or `pipeline()`, a command method only queues its command, and `exec()` sends
 * them. Those commands are reported as one batch, on `exec()`.
 *
 * SPI only loads this hook when the extension is installed.
 */
#[ExtensionDependency('redis', '^5.3 || ^6.0')]
final class PhpRedis implements Hook
{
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

    public function __construct()
    {
        $this->running = new WeakMap();
        $this->queued = new WeakMap();
    }

    /** @psalm-suppress ArgumentTypeCoercion The hooks declare the class they are registered for. */
    #[\Override]
    public function instrument(
        RedisConfiguration $configuration,
        HookManagerInterface $hookManager,
        RedisTracer $tracer,
    ): void {
        /** @psalm-suppress UnusedClosureParam */
        $postHook = function (Redis $redis, array $params, mixed $result, ?Throwable $exception) use ($tracer): void {
            $running = $this->running[$redis] ?? null;
            if ($running === null) {
                return;
            }
            unset($this->running[$redis]);
            [$scope, $errorBefore] = $running;

            // phpredis returns false for an error Redis replies with, and keeps the reply. The
            // reply stays until it is cleared, so only one this command produced counts.
            $error = $exception === null ? self::lastError($redis) : null;
            $tracer->end($scope, $exception, $error !== $errorBefore ? $error : null);
        };

        foreach (self::commandMethods() as $method => $commandName) {
            $hookManager->hook(
                Redis::class,
                $method,
                preHook: function (Redis $redis, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $commandName): void {
                    $command = $commandName === null
                        // rawCommand() takes the command as its first argument.
                        ? new Command(is_string($params[0] ?? null) ? $params[0] : '', array_slice($params, 1))
                        : new Command($commandName, $params);

                    if (self::mode($redis) !== Redis::ATOMIC) {
                        $queued = $this->queued[$redis] ?? [];
                        $queued[] = $command;
                        $this->queued[$redis] = $queued;

                        return;
                    }

                    $this->running[$redis] = [
                        $tracer->start($command, self::endpoint($redis), $class . '::' . $function, $filename, $lineno),
                        self::lastError($redis),
                    ];
                },
                postHook: $postHook,
            );
        }

        $hookManager->hook(
            Redis::class,
            'exec',
            preHook: function (Redis $redis, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
                /** @var list<Command> $queued */
                $queued = $this->queued[$redis] ?? [];
                unset($this->queued[$redis]);

                $operation = match (self::mode($redis)) {
                    Redis::PIPELINE => new Batch(Batch::PIPELINE, $queued),
                    Redis::MULTI => new Batch(Batch::MULTI, $queued),
                    default => new Command('EXEC'),
                };

                $this->running[$redis] = [
                    $tracer->start($operation, self::endpoint($redis), $class . '::' . $function, $filename, $lineno),
                    self::lastError($redis),
                ];
            },
            postHook: $postHook,
        );

        /** @psalm-suppress UnusedClosureParam */
        $hookManager->hook(
            Redis::class,
            'discard',
            preHook: function (Redis $redis, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
                unset($this->queued[$redis]);

                $this->running[$redis] = [
                    $tracer->start(new Command('DISCARD'), self::endpoint($redis), $class . '::' . $function, $filename, $lineno),
                    self::lastError($redis),
                ];
            },
            postHook: $postHook,
        );
    }

    /**
     * The command methods of the installed phpredis, each with the command it sends. The command is
     * null for rawCommand(), which is told its command when it is called.
     *
     * @return array<string, ?string>
     */
    private static function commandMethods(): array
    {
        $methods = [];
        foreach ((new ReflectionClass(Redis::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = strtolower($method->getName());
            if ($method->isStatic() || str_starts_with($name, '_') || in_array($name, self::NOT_COMMANDS, true)) {
                continue;
            }

            $methods[$method->getName()] = $name === 'rawcommand' ? null : (self::COMMAND_OF_METHOD[$name] ?? $name);
        }

        return $methods;
    }

    private static function mode(Redis $redis): int
    {
        try {
            return $redis->getMode();
        } catch (Throwable) {
            return Redis::ATOMIC;
        }
    }

    private static function lastError(Redis $redis): ?string
    {
        try {
            return $redis->getLastError();
        } catch (Throwable) {
            return null;
        }
    }

    private static function endpoint(Redis $redis): ?Endpoint
    {
        try {
            $host = $redis->getHost();
            if ($host === '') {
                return null;
            }

            $isSocket = str_starts_with($host, '/') || str_starts_with($host, 'unix:');

            return new Endpoint($host, $isSocket ? null : $redis->getPort(), (string) $redis->getDbNum());
        } catch (Throwable) {
            return null;
        }
    }
}
