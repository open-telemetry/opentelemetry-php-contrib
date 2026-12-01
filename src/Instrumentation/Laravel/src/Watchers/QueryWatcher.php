<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Laravel\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Str;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Contrib\Instrumentation\Laravel\LaravelInstrumentation;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Version;

class QueryWatcher extends Watcher
{
    public function __construct(
        private readonly InstrumentationContext $context,
    ) {
    }

    #[\Override]
    public function register(Application $app): void
    {
        $app->afterResolving('events', function (Dispatcher $dispatcher) {
            $dispatcher->listen(QueryExecuted::class, [$this, 'recordQuery']);
        });
    }

    /**
     * Record a query.
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function recordQuery(QueryExecuted $query): void
    {
        $nowInNs = Clock::getDefault()->now();

        $operationName = Str::upper(Str::before($query->sql, ' '));
        if (! in_array($operationName, ['SELECT', 'INSERT', 'UPDATE', 'DELETE'])) {
            $operationName = null;
        }

        $spanName = $operationName !== null ? 'sql ' . $operationName : 'sql';

        /** @psalm-suppress ArgumentTypeCoercion */
        $span = $this->context
            ->tracerProvider
            ->getTracer(
                LaravelInstrumentation::buildProviderName('query'),
                schemaUrl: Version::VERSION_1_45_0->url(),
            )
            ->spanBuilder($spanName)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setStartTimestamp($this->calculateQueryStartTime($nowInNs, $query->time))
            ->startSpan();

        $attributes = [
            DbAttributes::DB_SYSTEM_NAME => $this->getDbSystemName($query->connection->getDriverName()),
            DbAttributes::DB_NAMESPACE => $query->connection->getDatabaseName(),
            DbAttributes::DB_OPERATION_NAME => $operationName,
            DbAttributes::DB_QUERY_TEXT => $query->sql,

            ServerAttributes::SERVER_ADDRESS => $query->connection->getConfig('host'),
            ServerAttributes::SERVER_PORT => is_numeric($port = $query->connection->getConfig('port')) ? (int) $port : null,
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
     * Map Laravel's database driver names to OpenTelemetry's db.system values.
     *
     * @see Illuminate\Database\DatabaseManager::supportedDrivers() for the list of supported drivers.
     */
    private function getDbSystemName(string $driverName): string
    {
        return match ($driverName) {
            'mysql' => DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL,
            'pgsql' => DbAttributes::DB_SYSTEM_NAME_VALUE_POSTGRESQL,
            'mariadb' => DbAttributes::DB_SYSTEM_NAME_VALUE_MARIADB,
            'sqlsrv' => DbAttributes::DB_SYSTEM_NAME_VALUE_MICROSOFT_SQL_SERVER,
            default => $driverName,
        };
    }
}
