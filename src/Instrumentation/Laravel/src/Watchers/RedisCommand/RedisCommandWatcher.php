<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Laravel\Watchers\RedisCommand;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Redis\Events\CommandExecuted;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Contrib\Instrumentation\Laravel\LaravelInstrumentation;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Watchers\Watcher;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use Throwable;

/**
 * Watch the Redis Command event
 *
 * Call facade `Redis::enableEvents()` before using this watcher
 */
class RedisCommandWatcher extends Watcher
{
    public function __construct(
        private readonly InstrumentationContext $context,
    ) {
    }

    /** @psalm-suppress UndefinedInterfaceMethod */
    #[\Override]
    public function register(Application $app): void
    {
        $app->afterResolving('events', function (Dispatcher $dispatcher) {
            $dispatcher->listen(CommandExecuted::class, [$this, 'recordRedisCommand']);
        });
    }

    /**
     * Record a Redis command.
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function recordRedisCommand(CommandExecuted $event): void
    {
        $nowInNs = Clock::getDefault()->now();

        $operationName = strtoupper($event->command);

        /** @psalm-suppress ArgumentTypeCoercion */
        $span = $this->context
            ->tracerProvider
            ->getTracer(
                LaravelInstrumentation::buildProviderName('redis'),
                schemaUrl: Version::VERSION_1_45_0->url(),
            )
            ->spanBuilder($operationName)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setStartTimestamp($this->calculateQueryStartTime($nowInNs, $event->time))
            ->startSpan();

        // See https://opentelemetry.io/docs/specs/semconv/database/redis/
        $attributes = [
            DbAttributes::DB_SYSTEM_NAME => DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_REDIS,
            DbAttributes::DB_NAMESPACE => $this->fetchDbIndex($event->connection),
            DbAttributes::DB_OPERATION_NAME => $operationName,
            DbAttributes::DB_QUERY_TEXT => Serializer::serializeCommand($event->command, $event->parameters),
            ServerAttributes::SERVER_ADDRESS => $this->fetchDbHost($event->connection),
            ServerAttributes::SERVER_PORT => $this->fetchDbPort($event->connection),
        ];

        /** @psalm-suppress PossiblyInvalidArgument */
        $span->setAttributes($attributes);
        $span->end($nowInNs);
    }

    private function calculateQueryStartTime(int $nowInNs, float $queryTimeMs): int
    {
        return (int) ((float) $nowInNs - ($queryTimeMs * 1E6));
    }

    /**
     * The database index, as the string that `db.namespace` is.
     */
    private function fetchDbIndex(Connection $connection): ?string
    {
        try {
            if ($connection instanceof PhpRedisConnection) {
                return (string) $connection->client()->getDbNum();
            } elseif ($connection instanceof PredisConnection) {
                /** @psalm-suppress PossiblyUndefinedMethod */
                $database = $connection->client()->getConnection()->getParameters()->database;

                return $database === null ? null : (string) $database;
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function fetchDbPort(Connection $connection): ?int
    {
        try {
            if ($connection instanceof PhpRedisConnection) {
                $port = $connection->client()->getPort();
            } elseif ($connection instanceof PredisConnection) {
                /** @psalm-suppress PossiblyUndefinedMethod */
                $port = $connection->client()->getConnection()->getParameters()->port;
            } else {
                return null;
            }

            return is_numeric($port) ? (int) $port : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function fetchDbHost(Connection $connection): ?string
    {
        try {
            if ($connection instanceof PhpRedisConnection) {
                return $connection->client()->getHost();
            } elseif ($connection instanceof PredisConnection) {
                /** @psalm-suppress PossiblyUndefinedMethod */
                return $connection->client()->getConnection()->getParameters()->host;
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }
}
