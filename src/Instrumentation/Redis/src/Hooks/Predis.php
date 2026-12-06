<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis\Hooks;

use Nevay\SPI\ServiceProviderDependency\PackageDependency;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use OpenTelemetry\Contrib\Instrumentation\Redis\Batch;
use OpenTelemetry\Contrib\Instrumentation\Redis\Command;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Endpoint;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisTracer;
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Pipeline\Pipeline;
use Predis\Response\ErrorInterface;
use Throwable;
use WeakMap;

/**
 * Instruments Predis.
 *
 * Every command a client sends goes through `Client::executeCommand()`, so one hook covers them
 * all. A pipeline writes its commands to the connection itself, in `executePipeline()`, and is
 * reported as one batch.
 *
 * SPI only loads this hook when Predis is installed.
 */
#[PackageDependency('predis/predis', '^2.2 || ^3.0')]
final class Predis implements Hook
{
    /** @var WeakMap<object, ContextStorageScopeInterface> */
    private WeakMap $scopes;

    public function __construct()
    {
        $this->scopes = new WeakMap();
    }

    /** @psalm-suppress ArgumentTypeCoercion The hooks declare the class they are registered for. */
    #[\Override]
    public function instrument(
        RedisConfiguration $configuration,
        HookManagerInterface $hookManager,
        RedisTracer $tracer,
    ): void {
        /** @psalm-suppress UnusedClosureParam */
        $postHook = function (mixed $client, array $params, mixed $response, ?Throwable $exception) use ($tracer): void {
            if (!is_object($client)) {
                return;
            }
            $scope = $this->scopes[$client] ?? null;
            if ($scope === null) {
                return;
            }
            unset($this->scopes[$client]);

            // With the `exceptions` option off, Predis returns the error Redis replied with.
            $tracer->end($scope, $exception, $response instanceof ErrorInterface ? $response->getMessage() : null);
        };

        $hookManager->hook(
            Client::class,
            'executeCommand',
            preHook: function (Client $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
                $command = $params[0] ?? null;
                if (!$command instanceof CommandInterface) {
                    return;
                }

                $scope = $tracer->start(
                    new Command($command->getId(), $command->getArguments()),
                    self::endpoint($client->getConnection()),
                    $class . '::' . $function,
                    $filename,
                    $lineno,
                );
                if ($scope !== null) {
                    $this->scopes[$client] = $scope;
                }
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
                    return;
                }

                $commands = [];
                foreach ($queued as $command) {
                    if ($command instanceof CommandInterface) {
                        $commands[] = new Command($command->getId(), $command->getArguments());
                    }
                }

                $scope = $tracer->start(
                    new Batch(Batch::PIPELINE, $commands),
                    $connection instanceof ConnectionInterface ? self::endpoint($connection) : null,
                    $class . '::' . $function,
                    $filename,
                    $lineno,
                );
                if ($scope !== null) {
                    $this->scopes[$pipeline] = $scope;
                }
            },
            postHook: $postHook,
        );
    }

    /**
     * A connection to one server knows its parameters. A cluster or a replication set does not have
     * one server to report.
     */
    private static function endpoint(ConnectionInterface $connection): ?Endpoint
    {
        if (!$connection instanceof NodeConnectionInterface) {
            return null;
        }

        try {
            $parameters = $connection->getParameters()->toArray();
            $isSocket = ($parameters['scheme'] ?? null) === 'unix';
            $address = $isSocket ? ($parameters['path'] ?? null) : ($parameters['host'] ?? null);
            $port = $isSocket ? null : ($parameters['port'] ?? null);
            // The database of the parameters is the one selected on connecting. Without one it is
            // 0 until the application selects another, which the parameters would not show.
            $database = $parameters['database'] ?? null;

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
