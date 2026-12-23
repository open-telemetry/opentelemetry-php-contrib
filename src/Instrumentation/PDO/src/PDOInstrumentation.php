<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\PDO;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use function OpenTelemetry\Instrumentation\hook;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Metrics\DbMetrics;
use OpenTelemetry\SemConv\Version;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;
use WeakMap;

/** @phan-file-suppress PhanUndeclaredClassMethod */
class PDOInstrumentation
{
    public const NAME = 'pdo';
    private const UNDEFINED = 'undefined';
    private const OPERATION_START = 'pdo.operation.start';
    private const OPERATION_ATTRIBUTES = 'pdo.operation.attributes';
    private const METRIC_ATTRIBUTES = [
        DbAttributes::DB_SYSTEM_NAME => true,
        DbAttributes::DB_NAMESPACE => true,
        ServerAttributes::SERVER_ADDRESS => true,
        ServerAttributes::SERVER_PORT => true,
    ];

    /** @var WeakMap<MeterInterface, HistogramInterface>|null */
    private static ?WeakMap $durationHistograms = null;

    public static function register(): void
    {
        $instrumentation = new CachedInstrumentation(
            'io.opentelemetry.contrib.php.pdo',
            null,
            Version::VERSION_1_36_0->url(),
        );
        $pdoTracker = new PDOTracker();

        // Hook for the new PDO::connect static method
        if (method_exists(PDO::class, 'connect')) {
            hook(
                PDO::class,
                'connect',
                pre: static function (
                    $object,
                    array $params,
                    string $class,
                    string $function,
                    ?string $filename,
                    ?int $lineno,
                ) use ($instrumentation) {
                    /** @psalm-suppress ArgumentTypeCoercion */
                    $builder = self::makeBuilder($instrumentation, 'PDO::connect', $function, $class, $filename, $lineno)
                        ->setSpanKind(SpanKind::KIND_CLIENT);

                    $parent = Context::getCurrent();
                    $span = $builder->startSpan();
                    Context::storage()->attach($span->storeInContext($parent));
                },
                post: static function (
                    $object,
                    array $params,
                    $result,
                    ?Throwable $exception,
                ) use ($pdoTracker) {
                    $scope = Context::storage()->scope();
                    if (!$scope) {
                        return;
                    }
                    $span = Span::fromContext($scope->context());

                    $dsn = $params[0] ?? '';

                    // guard against PDO::connect returning a string
                    if ($result instanceof PDO) {
                        $attributes = $pdoTracker->trackPdoAttributes($result, $dsn);
                        $span->setAttributes($attributes);
                    }

                    self::end($exception);
                }
            );
        }

        hook(
            PDO::class,
            '__construct',
            pre: static function (PDO $pdo, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($instrumentation) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDO::__construct', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT);
                $parent = Context::getCurrent();
                $span = $builder->startSpan();
                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (PDO $pdo, array $params, mixed $statement, ?Throwable $exception) use ($pdoTracker) {
                $scope = Context::storage()->scope();
                if (!$scope) {
                    return;
                }
                $span = Span::fromContext($scope->context());

                $dsn = $params[0] ?? '';

                $attributes = $pdoTracker->trackPdoAttributes($pdo, $dsn);
                $span->setAttributes($attributes);

                self::end($exception);
            }
        );

        hook(
            PDO::class,
            'query',
            pre: static function (PDO $pdo, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDO::query', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT);
                $query = $params[0] ?? null;
                // The UTF-8 conversion is only for the (protobuf-safe) span attribute. It must
                // not be assigned back to $query, which may be returned as the executed statement
                // when sqlcommenter is present: converting would replace non-UTF-8 bytes with `?`
                // and corrupt binary literals (BINARY/VARBINARY/BLOB) on the wire. See #1960.
                $displayQuery = is_string($query) ? mb_convert_encoding($query, 'UTF-8') : self::UNDEFINED;
                if ($class === PDO::class) {
                    $builder->setAttribute(DbAttributes::DB_QUERY_TEXT, $displayQuery);
                }
                $parent = Context::getCurrent();
                $start = Clock::getDefault()->now();
                $span = $builder->setStartTimestamp($start)->startSpan();

                $attributes = $pdoTracker->trackedAttributesForPdo($pdo);
                $span->setAttributes($attributes);

                $scope = Context::storage()->attach($span->storeInContext($parent));
                if ($class === PDO::class) {
                    self::trackOperation($scope, $start, $attributes);
                }

                if (class_exists('OpenTelemetry\Contrib\SqlCommenter\SqlCommenter') && is_string($query)) {
                    if (array_key_exists(DbAttributes::DB_SYSTEM_NAME, $attributes)) {
                        /** @psalm-suppress PossiblyInvalidCast */
                        switch ((string) $attributes[DbAttributes::DB_SYSTEM_NAME]) {
                            case 'postgresql':
                            case 'mysql':
                                /**
                                 * @psalm-suppress UndefinedClass
                                 */
                                $commenter = \OpenTelemetry\Contrib\SqlCommenter\SqlCommenter::getInstance();
                                $query = $commenter->inject($query);
                                if ($commenter->isAttributeEnabled()) {
                                    $span->setAttributes([
                                        DbAttributes::DB_QUERY_TEXT => mb_convert_encoding($query, 'UTF-8'),
                                    ]);
                                }

                                return [
                                    0 => $query,
                                ];
                            default:
                                // Do nothing, not a database we want to propagate
                                break;
                        }
                    }
                }

                return [];
            },
            post: static function (PDO $pdo, array $params, mixed $retval, ?Throwable $exception) use ($instrumentation) {
                self::end($exception, $instrumentation, $retval === false ? $pdo->errorInfo() : null);
            }
        );

        hook(
            PDO::class,
            'exec',
            pre: static function (PDO $pdo, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDO::exec', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT);
                $query = $params[0] ?? null;
                // The UTF-8 conversion is only for the (protobuf-safe) span attribute. It must
                // not be assigned back to $query, which may be returned as the executed statement
                // when sqlcommenter is present: converting would replace non-UTF-8 bytes with `?`
                // and corrupt binary literals (BINARY/VARBINARY/BLOB) on the wire. See #1960.
                $displayQuery = is_string($query) ? mb_convert_encoding($query, 'UTF-8') : self::UNDEFINED;
                if ($class === PDO::class) {
                    $builder->setAttribute(DbAttributes::DB_QUERY_TEXT, $displayQuery);
                }
                $parent = Context::getCurrent();
                $start = Clock::getDefault()->now();
                $span = $builder->setStartTimestamp($start)->startSpan();

                $attributes = $pdoTracker->trackedAttributesForPdo($pdo);
                $span->setAttributes($attributes);

                $scope = Context::storage()->attach($span->storeInContext($parent));
                if ($class === PDO::class) {
                    self::trackOperation($scope, $start, $attributes);
                }

                if (class_exists('OpenTelemetry\Contrib\SqlCommenter\SqlCommenter') && is_string($query)) {
                    if (array_key_exists(DbAttributes::DB_SYSTEM_NAME, $attributes)) {
                        /** @psalm-suppress PossiblyInvalidCast */
                        switch ((string) $attributes[DbAttributes::DB_SYSTEM_NAME]) {
                            case 'postgresql':
                            case 'mysql':
                                /**
                                 * @psalm-suppress UndefinedClass
                                 */
                                $commenter = \OpenTelemetry\Contrib\SqlCommenter\SqlCommenter::getInstance();
                                $query = $commenter->inject($query);
                                if ($commenter->isAttributeEnabled()) {
                                    $span->setAttributes([
                                        DbAttributes::DB_QUERY_TEXT => mb_convert_encoding($query, 'UTF-8'),
                                    ]);
                                }

                                return [
                                    0 => $query,
                                ];
                            default:
                                // Do nothing, not a database we want to propagate
                                break;
                        }
                    }
                }

                return [];
            },
            post: static function (PDO $pdo, array $params, mixed $retval, ?Throwable $exception) use ($instrumentation) {
                self::end($exception, $instrumentation, $retval === false ? $pdo->errorInfo() : null);
            }
        );

        hook(
            PDO::class,
            'prepare',
            pre: static function (PDO $pdo, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDO::prepare', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT);
                if ($class === PDO::class) {
                    $builder->setAttribute(DbAttributes::DB_QUERY_TEXT, mb_convert_encoding($params[0] ?? 'undefined', 'UTF-8'));
                }
                $parent = Context::getCurrent();
                $span = $builder->startSpan();

                $attributes = $pdoTracker->trackedAttributesForPdo($pdo);
                $span->setAttributes($attributes);

                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (PDO $pdo, array $params, mixed $statement, ?Throwable $exception) use ($pdoTracker) {
                if ($statement instanceof PDOStatement) {
                    $pdoTracker->trackStatement($statement, $pdo, Span::getCurrent()->getContext());
                }

                self::end($exception, errorInfo: $statement === false ? $pdo->errorInfo() : null);
            }
        );

        hook(
            PDO::class,
            'beginTransaction',
            pre: static function (PDO $pdo, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDO::beginTransaction', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT);
                $parent = Context::getCurrent();
                $span = $builder->startSpan();

                $attributes = $pdoTracker->trackedAttributesForPdo($pdo);
                $span->setAttributes($attributes);

                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (PDO $pdo, array $params, mixed $retval, ?Throwable $exception) {
                self::end($exception, errorInfo: $retval === false ? $pdo->errorInfo() : null);
            }
        );

        hook(
            PDO::class,
            'commit',
            pre: static function (PDO $pdo, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDO::commit', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT);
                $parent = Context::getCurrent();
                $span = $builder->startSpan();

                $attributes = $pdoTracker->trackedAttributesForPdo($pdo);
                $span->setAttributes($attributes);

                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (PDO $pdo, array $params, mixed $retval, ?Throwable $exception) {
                self::end($exception, errorInfo: $retval === false ? $pdo->errorInfo() : null);
            }
        );

        hook(
            PDO::class,
            'rollBack',
            pre: static function (PDO $pdo, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDO::rollBack', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT);
                $parent = Context::getCurrent();
                $span = $builder->startSpan();

                $attributes = $pdoTracker->trackedAttributesForPdo($pdo);
                $span->setAttributes($attributes);

                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (PDO $pdo, array $params, mixed $retval, ?Throwable $exception) {
                self::end($exception, errorInfo: $retval === false ? $pdo->errorInfo() : null);
            }
        );

        hook(
            PDOStatement::class,
            'fetchAll',
            pre: static function (PDOStatement $statement, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                $attributes = $pdoTracker->trackedAttributesForStatement($statement);
                if (self::isDistributeStatementToLinkedSpansEnabled()) {
                    /** @psalm-suppress InvalidArrayAssignment */
                    $attributes[DbAttributes::DB_QUERY_TEXT] = $statement->queryString;
                }
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDOStatement::fetchAll', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->setAttributes($attributes);
                if ($spanContext = $pdoTracker->getSpanForPreparedStatement($statement)) {
                    $builder->addLink($spanContext);
                }
                $parent = Context::getCurrent();
                $span = $builder->startSpan();

                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (PDOStatement $statement, array $params, mixed $retval, ?Throwable $exception) {
                self::end($exception);
            }
        );

        hook(
            PDOStatement::class,
            'execute',
            pre: static function (PDOStatement $statement, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($pdoTracker, $instrumentation) {
                $attributes = $pdoTracker->trackedAttributesForStatement($statement);

                if (self::isDistributeStatementToLinkedSpansEnabled()) {
                    /** @psalm-suppress InvalidArrayAssignment */
                    $attributes[DbAttributes::DB_QUERY_TEXT] = $statement->queryString;
                }

                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = self::makeBuilder($instrumentation, 'PDOStatement::execute', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->setAttributes($attributes);
                if ($spanContext = $pdoTracker->getSpanForPreparedStatement($statement)) {
                    $builder->addLink($spanContext);
                }
                $parent = Context::getCurrent();
                $start = Clock::getDefault()->now();
                $span = $builder->setStartTimestamp($start)->startSpan();
                $scope = Context::storage()->attach($span->storeInContext($parent));
                if ($class === PDOStatement::class) {
                    self::trackOperation($scope, $start, $attributes);
                }
            },
            post: static function (PDOStatement $statement, array $params, mixed $retval, ?Throwable $exception) use ($instrumentation) {
                self::end($exception, $instrumentation, $retval === false ? $statement->errorInfo() : null);
            }
        );
    }
    private static function makeBuilder(
        CachedInstrumentation $instrumentation,
        string $name,
        string $function,
        string $class,
        ?string $filename,
        ?int $lineno
    ): SpanBuilderInterface {
        /** @psalm-suppress ArgumentTypeCoercion */
        return $instrumentation->tracer()
                    ->spanBuilder($name)
                    ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, sprintf('%s::%s', $class, $function))
                    ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
                    ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno);
    }
    /**
     * @param array|null $errorInfo set when the operation returned false, as it
     *     does without throwing in PDO::ERRMODE_SILENT and PDO::ERRMODE_WARNING
     */
    private static function end(?Throwable $exception, ?CachedInstrumentation $instrumentation = null, ?array $errorInfo = null): void
    {
        $scope = Context::storage()->scope();
        if (!$scope) {
            return;
        }
        $scope->detach();
        $span = Span::fromContext($scope->context());
        if ($exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        } elseif ($errorInfo !== null) {
            $span->setStatus(StatusCode::STATUS_ERROR, isset($errorInfo[2]) ? (string) $errorInfo[2] : null);
        }

        $start = $scope[self::OPERATION_START] ?? null;
        if ($instrumentation === null || !is_int($start)) {
            $span->end();

            return;
        }

        $end = Clock::getDefault()->now();
        $span->end($end);
        /** @var array<non-empty-string, bool|int|float|string|array|null> $attributes */
        $attributes = $scope[self::OPERATION_ATTRIBUTES];
        self::recordDuration($instrumentation, $end - $start, $attributes, $exception, $errorInfo, $scope->context());
    }

    /**
     * Operations without a known db.system.name, such as on a statement that
     * PDO::query() returned, are not recorded, as the attribute is required.
     *
     * @param array<non-empty-string, bool|int|float|string|array|null> $attributes
     */
    private static function trackOperation(ContextStorageScopeInterface $scope, int $start, array $attributes): void
    {
        if (!isset($attributes[DbAttributes::DB_SYSTEM_NAME])) {
            return;
        }
        $scope[self::OPERATION_START] = $start;
        $scope[self::OPERATION_ATTRIBUTES] = array_intersect_key($attributes, self::METRIC_ATTRIBUTES);
    }

    /**
     * @param array<non-empty-string, bool|int|float|string|array|null> $attributes
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/database/database-metrics.md#metric-dbclientoperationduration
     */
    private static function recordDuration(
        CachedInstrumentation $instrumentation,
        int $durationNanos,
        array $attributes,
        ?Throwable $exception,
        ?array $errorInfo,
        ContextInterface $context,
    ): void {
        $histogram = self::durationHistogram($instrumentation);
        if (!$histogram->isEnabled()) {
            return;
        }

        if ($exception !== null || $errorInfo !== null) {
            if ($exception instanceof PDOException) {
                $errorInfo = $exception->errorInfo;
            }
            $statusCode = $errorInfo !== null ? self::responseStatusCode($errorInfo, $attributes[DbAttributes::DB_SYSTEM_NAME] ?? null) : null;
            if ($statusCode !== null) {
                $attributes[DbAttributes::DB_RESPONSE_STATUS_CODE] = $statusCode;
            }
            $attributes[ErrorAttributes::ERROR_TYPE] = $statusCode ?? ($exception !== null ? $exception::class : ErrorAttributes::ERROR_TYPE_VALUE_OTHER);
        }

        $histogram->record($durationNanos / ClockInterface::NANOS_PER_SECOND, $attributes, $context);
    }

    /**
     * Kept per meter. Dropping the instrument releases its streams under an
     * immediate staleness handler, and one instance kept for good would stay
     * a no-op when the meter provider is set up after the first operation.
     */
    private static function durationHistogram(CachedInstrumentation $instrumentation): HistogramInterface
    {
        $meter = $instrumentation->meter();
        /** @psalm-suppress PropertyTypeCoercion */
        self::$durationHistograms ??= new WeakMap();

        return self::$durationHistograms[$meter] ??= $meter->createHistogram(
            DbMetrics::DB_CLIENT_OPERATION_DURATION,
            's',
            'Duration of database client operations.',
            ['ExplicitBucketBoundaries' => [0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1, 5, 10]],
        );
    }

    /**
     * PostgreSQL reports SQLSTATE codes. Other systems have more specific
     * driver codes, which are preferred when present.
     *
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/database/sql.md
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/database/oracledb.md
     */
    private static function responseStatusCode(array $errorInfo, mixed $system): ?string
    {
        /** @var mixed $sqlState */
        $sqlState = $errorInfo[0] ?? null;
        /** @var mixed $driverCode */
        $driverCode = $errorInfo[1] ?? null;
        if ($system === 'oracle.db' && is_int($driverCode)) {
            return sprintf('ORA-%05d', $driverCode);
        }
        $code = $system === 'postgresql' ? $sqlState : ($driverCode ?? $sqlState);

        return is_int($code) || (is_string($code) && $code !== '') ? (string) $code : null;
    }

    private static function isDistributeStatementToLinkedSpansEnabled(): bool
    {
        if (class_exists('OpenTelemetry\SDK\Common\Configuration\Configuration')) {
            return Configuration::getBoolean('OTEL_PHP_INSTRUMENTATION_PDO_DISTRIBUTE_STATEMENT_TO_LINKED_SPANS', false);
        }

        return filter_var(get_cfg_var('otel.instrumentation.pdo.distribute_statement_to_linked_spans'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
