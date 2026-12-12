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
     * The scope of each call that is running, innermost last. A call that is not reported has a
     * null one, so that its end is not taken for the end of the call around it: Predis calls
     * `executeCommand()` from within itself, to send `EVAL` when Redis does not know a script.
     *
     * @var WeakMap<object, list<?ContextStorageScopeInterface>>
     */
    private WeakMap $scopes;

    public function __construct()
    {
        $this->scopes = new WeakMap();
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
            /** @var list<?ContextStorageScopeInterface> $scopes */
            $scopes = $this->scopes[$client] ?? [];
            $scope = array_pop($scopes);
            if ($scopes === []) {
                unset($this->scopes[$client]);
            } else {
                $this->scopes[$client] = $scopes;
            }
            if ($scope === null) {
                return;
            }

            $tracer->end($scope, $exception, self::error($response));
        };

        $hookManager->hook(
            Client::class,
            'executeCommand',
            preHook: function (Client $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
                $command = $params[0] ?? null;

                $this->push($client, $command instanceof CommandInterface ? $tracer->start(
                    new Command($command->getId(), $command->getArguments()),
                    self::endpoint($client->getConnection()),
                    $class . '::' . $function,
                    $filename,
                    $lineno,
                ) : null);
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

                $commands = [];
                foreach ($queued as $command) {
                    if ($command instanceof CommandInterface) {
                        $commands[] = new Command($command->getId(), $command->getArguments());
                    }
                }

                $this->push($pipeline, $tracer->start(
                    new Batch(Batch::PIPELINE, $commands),
                    $connection instanceof ConnectionInterface ? self::endpoint($connection) : null,
                    $class . '::' . $function,
                    $filename,
                    $lineno,
                ));
            },
            postHook: $postHook,
        );
    }

    private function push(object $client, ?ContextStorageScopeInterface $scope): void
    {
        /** @var list<?ContextStorageScopeInterface> $scopes */
        $scopes = $this->scopes[$client] ?? [];
        $scopes[] = $scope;
        $this->scopes[$client] = $scopes;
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
