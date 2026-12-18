<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\PDO;

use function is_array;
use function is_int;
use function is_string;
use function method_exists;
use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\PDOConfiguration;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use PDO;
use PDOException;
use PDOStatement;
use function preg_match;
use function sprintf;
use Throwable;

/**
 * Records `PDO` and `PDOStatement` calls as spans that follow the database semantic conventions.
 *
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/database-spans.md
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/sql.md
 *
 * @phan-file-suppress PhanUndeclaredClassMethod
 * @psalm-suppress UnusedClass
 */
#[ExtensionDependency('opentelemetry', '^1.0')]
final class PDOInstrumentation implements Instrumentation
{
    public const NAME = 'pdo';

    private const TRACER_NAME = 'io.opentelemetry.contrib.php.pdo';

    /**
     * The databases whose own error codes say more than SQLSTATE does. The conventions ask for the
     * most specific code there is.
     */
    private const SYSTEMS_WITH_VENDOR_CODES = [
        DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL => true,
        DbAttributes::DB_SYSTEM_NAME_VALUE_MARIADB => true,
        DbAttributes::DB_SYSTEM_NAME_VALUE_MICROSOFT_SQL_SERVER => true,
        DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_ORACLE_DB => true,
        DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_SQLITE => true,
        DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_IBM_DB2 => true,
    ];

    /** The databases the SQL commenter can propagate context to. */
    private const SYSTEMS_WITH_SQL_COMMENTER = [
        DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL => true,
        DbAttributes::DB_SYSTEM_NAME_VALUE_MARIADB => true,
        DbAttributes::DB_SYSTEM_NAME_VALUE_POSTGRESQL => true,
    ];

    #[\Override]
    public function register(HookManagerInterface $hookManager, ConfigProperties $configuration, InstrumentationContext $context): void
    {
        $config = $configuration->get(PDOConfiguration::class) ?? new PDOConfiguration();
        if (!$config instanceof PDOConfiguration || !$config->enabled) {
            return;
        }

        $tracer = $context->tracerProvider->getTracer(self::TRACER_NAME, schemaUrl: Version::VERSION_1_45_0->url());
        $tracker = new PDOTracker();

        $this->hookConnection($hookManager, $tracer, $tracker);
        $this->hookQuery($hookManager, $tracer, $tracker, 'query');
        $this->hookQuery($hookManager, $tracer, $tracker, 'exec');
        $this->hookPrepare($hookManager, $tracer, $tracker);
        $this->hookTransaction($hookManager, $tracer, $tracker, 'beginTransaction', 'BEGIN');
        $this->hookTransaction($hookManager, $tracer, $tracker, 'commit', 'COMMIT');
        $this->hookTransaction($hookManager, $tracer, $tracker, 'rollBack', 'ROLLBACK');
        $this->hookExecute($hookManager, $tracer, $tracker);
        $this->hookFetchAll($hookManager, $tracer, $tracker, $config->distributeStatementToLinkedSpans);
    }

    /**
     * Making a connection is not a database operation, so its span is named after the call. It
     * carries what the DSN says about the connection from its start, and what the connection
     * itself says once it is made.
     */
    private function hookConnection(HookManagerInterface $hookManager, TracerInterface $tracer, PDOTracker $tracker): void
    {
        $pre = static function (mixed $pdo, array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer): void {
            $dsn = $params[0] ?? null;
            self::start(
                self::builder($tracer, 'PDO::' . $function, $class, $function, $filename, $lineno),
                is_string($dsn) ? PDOTracker::attributesFromDsn($dsn) : [],
            );
        };
        $post = static function (mixed $pdo, array $params, mixed $result, ?Throwable $exception) use ($tracker): void {
            $span = Span::getCurrent();
            $dsn = $params[0] ?? null;
            $dsn = is_string($dsn) ? $dsn : '';
            // PDO::connect() is static, and returns the connection that the constructor is called on.
            $pdo = $pdo instanceof PDO ? $pdo : $result;

            if ($exception === null && $pdo instanceof PDO) {
                $attributes = $tracker->trackPdoAttributes($pdo, $dsn);
                $span->setAttributes($attributes);
            } else {
                $attributes = PDOTracker::attributesFromDsn($dsn);
            }

            self::end($exception, null, $attributes);
        };

        // PDO::connect() was added in PHP 8.4.
        if (method_exists(PDO::class, 'connect')) {
            $hookManager->hook(PDO::class, 'connect', preHook: $pre, postHook: $post);
        }
        $hookManager->hook(PDO::class, '__construct', preHook: $pre, postHook: $post);
    }

    /**
     * `PDO::query()` and `PDO::exec()` send a query as it is, so its literals are taken out of
     * the text that is reported.
     */
    private function hookQuery(HookManagerInterface $hookManager, TracerInterface $tracer, PDOTracker $tracker, string $method): void
    {
        $hookManager->hook(
            PDO::class,
            $method,
            preHook: static function (PDO $pdo, array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $tracker): array {
                $attributes = $tracker->trackedAttributesForPdo($pdo);
                $system = self::system($attributes);
                $sql = $params[0] ?? null;
                $query = is_string($sql) ? SqlQuery::literal($sql, $system) : null;

                $span = self::start(
                    self::builder($tracer, self::name($query?->summary, null, $attributes), $class, $function, $filename, $lineno),
                    $attributes,
                    $query,
                );

                /**
                 * The comment is added to the query as it was given, and never to the text that is
                 * reported: converting or redacting what is sent would change the query. See #1960.
                 *
                 * @psalm-suppress UndefinedClass
                 */
                if (is_string($sql) && $system !== null && isset(self::SYSTEMS_WITH_SQL_COMMENTER[$system]) && class_exists(\OpenTelemetry\Contrib\SqlCommenter\SqlCommenter::class)) {
                    $commenter = \OpenTelemetry\Contrib\SqlCommenter\SqlCommenter::getInstance();
                    $sql = $commenter->inject($sql);
                    if ($commenter->isAttributeEnabled()) {
                        $span->setAttribute(DbAttributes::DB_QUERY_TEXT, SqlQuery::literal($sql, $system)->text);
                    }

                    return [0 => $sql];
                }

                return [];
            },
            postHook: static function (PDO $pdo, array $params, mixed $result, ?Throwable $exception) use ($tracker): void {
                $attributes = $tracker->trackedAttributesForPdo($pdo);
                if ($result instanceof PDOStatement) {
                    // PDO::query() returns a statement, whose rows can be fetched and which can be run again.
                    $tracker->trackStatement(
                        $result,
                        $pdo,
                        Span::getCurrent()->getContext(),
                        SqlQuery::literal($result->queryString, self::system($attributes)),
                    );
                }

                self::end($exception, $result === false ? $pdo->errorInfo() : null, $attributes);
            },
        );
    }

    /**
     * Preparing a statement does not run its query, so the span is named after the call. The
     * spans of the statement link to it.
     */
    private function hookPrepare(HookManagerInterface $hookManager, TracerInterface $tracer, PDOTracker $tracker): void
    {
        $hookManager->hook(
            PDO::class,
            'prepare',
            preHook: static function (PDO $pdo, array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $tracker): void {
                $attributes = $tracker->trackedAttributesForPdo($pdo);
                $sql = $params[0] ?? null;
                $query = is_string($sql) ? SqlQuery::parameterized($sql, self::system($attributes)) : null;

                $span = self::start(self::builder($tracer, 'PDO::prepare', $class, $function, $filename, $lineno), $attributes);
                if ($query !== null) {
                    $span->setAttribute(DbAttributes::DB_QUERY_TEXT, $query->text);
                }
            },
            postHook: static function (PDO $pdo, array $params, mixed $statement, ?Throwable $exception) use ($tracker): void {
                $attributes = $tracker->trackedAttributesForPdo($pdo);
                if ($statement instanceof PDOStatement) {
                    $tracker->trackStatement(
                        $statement,
                        $pdo,
                        Span::getCurrent()->getContext(),
                        SqlQuery::parameterized($statement->queryString, self::system($attributes)),
                    );
                }

                self::end($exception, $statement === false ? $pdo->errorInfo() : null, $attributes);
            },
        );
    }

    /**
     * A transaction is started and ended through calls that name one operation each.
     */
    private function hookTransaction(HookManagerInterface $hookManager, TracerInterface $tracer, PDOTracker $tracker, string $method, string $operation): void
    {
        $hookManager->hook(
            PDO::class,
            $method,
            preHook: static function (PDO $pdo, array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $tracker, $operation): void {
                $attributes = $tracker->trackedAttributesForPdo($pdo);

                self::start(
                    self::builder($tracer, self::name(null, $operation, $attributes), $class, $function, $filename, $lineno)
                        ->setAttribute(DbAttributes::DB_OPERATION_NAME, $operation),
                    $attributes,
                );
            },
            postHook: static function (PDO $pdo, array $params, mixed $result, ?Throwable $exception) use ($tracker): void {
                self::end($exception, $result === false ? $pdo->errorInfo() : null, $tracker->trackedAttributesForPdo($pdo));
            },
        );
    }

    /**
     * `PDOStatement::execute()` runs the query of a prepared statement. The query takes its values
     * as parameters, so its text is reported as it was prepared.
     */
    private function hookExecute(HookManagerInterface $hookManager, TracerInterface $tracer, PDOTracker $tracker): void
    {
        $hookManager->hook(
            PDOStatement::class,
            'execute',
            preHook: static function (PDOStatement $statement, array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $tracker): void {
                $attributes = $tracker->trackedAttributesForStatement($statement);
                $query = $tracker->queryForStatement($statement, self::system($attributes));

                self::start(
                    self::builder($tracer, self::name($query->summary, null, $attributes), $class, $function, $filename, $lineno),
                    $attributes,
                    $query,
                    $tracker->getSpanForPreparedStatement($statement),
                );
            },
            postHook: static function (PDOStatement $statement, array $params, mixed $result, ?Throwable $exception) use ($tracker): void {
                self::end($exception, $result === false ? $statement->errorInfo() : null, $tracker->trackedAttributesForStatement($statement));
            },
        );
    }

    /**
     * Fetching the rows of a statement does not run a query, so the span is named after the call.
     *
     * @param bool $withQueryText whether the span carries the text of the statement's query, for
     *        backends that do not show the link to the span of the `PDO::prepare` call
     */
    private function hookFetchAll(HookManagerInterface $hookManager, TracerInterface $tracer, PDOTracker $tracker, bool $withQueryText): void
    {
        $hookManager->hook(
            PDOStatement::class,
            'fetchAll',
            preHook: static function (PDOStatement $statement, array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $tracker, $withQueryText): void {
                $attributes = $tracker->trackedAttributesForStatement($statement);

                $span = self::start(
                    self::builder($tracer, 'PDOStatement::fetchAll', $class, $function, $filename, $lineno),
                    $attributes,
                    null,
                    $tracker->getSpanForPreparedStatement($statement),
                );
                if ($withQueryText) {
                    $span->setAttribute(DbAttributes::DB_QUERY_TEXT, $tracker->queryForStatement($statement, self::system($attributes))->text);
                }
            },
            postHook: static function (PDOStatement $statement, array $params, mixed $result, ?Throwable $exception) use ($tracker): void {
                self::end($exception, null, $tracker->trackedAttributesForStatement($statement));
            },
        );
    }

    /**
     * @param non-empty-string $name
     */
    private static function builder(TracerInterface $tracer, string $name, ?string $class, string $function, ?string $filename, ?int $lineno): SpanBuilderInterface
    {
        return $tracer
            ->spanBuilder($name)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, $class === null ? $function : sprintf('%s::%s', $class, $function))
            ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
            ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno);
    }

    /**
     * Starts the span and makes it the current one. What is known about the connection and the
     * query is set before the span starts, where a sampler can see it.
     *
     * @param array<non-empty-string, int|string> $attributes the attributes of the connection
     */
    private static function start(SpanBuilderInterface $builder, array $attributes, ?SqlQuery $query = null, ?SpanContextInterface $link = null): \OpenTelemetry\API\Trace\SpanInterface
    {
        $builder->setAttributes($attributes);
        if ($query !== null) {
            $builder->setAttribute(DbAttributes::DB_QUERY_TEXT, $query->text);
            $builder->setAttribute(DbAttributes::DB_QUERY_SUMMARY, $query->summary);
        }
        if ($link !== null) {
            $builder->addLink($link);
        }

        $parent = Context::getCurrent();
        $span = $builder->setParent($parent)->startSpan();
        Context::storage()->attach($span->storeInContext($parent));

        return $span;
    }

    /**
     * Ends the current span, which is the one the pre hook started.
     *
     * @param array|null $errorInfo what `errorInfo()` returns, for a call that failed without throwing
     * @param array<non-empty-string, int|string> $attributes the attributes of the connection
     */
    private static function end(?Throwable $exception, ?array $errorInfo, array $attributes): void
    {
        $scope = Context::storage()->scope();
        if (!$scope) {
            return;
        }
        $scope->detach();
        $span = Span::fromContext($scope->context());

        if ($exception !== null || $errorInfo !== null) {
            if ($exception instanceof PDOException && is_array($exception->errorInfo)) {
                $errorInfo = $exception->errorInfo;
            }
            $statusCode = self::statusCode(self::system($attributes), $exception, $errorInfo);
            $message = $errorInfo[2] ?? null;

            $span->setAttribute(DbAttributes::DB_RESPONSE_STATUS_CODE, $statusCode);
            $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception !== null ? $exception::class : ($statusCode ?? ErrorAttributes::ERROR_TYPE_VALUE_OTHER));
            if ($exception !== null) {
                $span->recordException($exception);
            }
            $span->setStatus(StatusCode::STATUS_ERROR, $exception?->getMessage() ?? (is_string($message) ? $message : ''));
        }

        $span->end();
    }

    /**
     * The span name the conventions ask for: the summary of the query, or else the operation and
     * what it is on, or else what it is on, or else the database system.
     *
     * @param array<non-empty-string, int|string> $attributes the attributes of the connection
     * @return non-empty-string
     */
    private static function name(?string $summary, ?string $operation, array $attributes): string
    {
        if ($summary !== null && $summary !== '') {
            return $summary;
        }

        $target = $attributes[DbAttributes::DB_NAMESPACE] ?? null;
        if ($target === null && isset($attributes[ServerAttributes::SERVER_ADDRESS])) {
            $target = $attributes[ServerAttributes::SERVER_ADDRESS];
            if (isset($attributes[ServerAttributes::SERVER_PORT])) {
                $target .= ':' . $attributes[ServerAttributes::SERVER_PORT];
            }
        }
        $target = $target === null ? '' : (string) $target;

        if ($operation !== null && $operation !== '') {
            return $target === '' ? $operation : $operation . ' ' . $target;
        }
        if ($target !== '') {
            return $target;
        }

        $system = self::system($attributes);

        return $system === null || $system === '' ? DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_OTHER_SQL : $system;
    }

    /**
     * @param array<non-empty-string, int|string> $attributes the attributes of the connection
     */
    private static function system(array $attributes): ?string
    {
        $system = $attributes[DbAttributes::DB_SYSTEM_NAME] ?? null;

        return is_string($system) ? $system : null;
    }

    /**
     * `db.response.status_code`: the code of the database for the error, where the database has
     * codes that say more than SQLSTATE, and SQLSTATE otherwise. Both, as `SQLSTATE/code`, for a
     * database this does not know.
     *
     * @param array|null $errorInfo SQLSTATE, the code of the driver, and its message
     */
    private static function statusCode(?string $system, ?Throwable $exception, ?array $errorInfo): ?string
    {
        $sqlState = $errorInfo[0] ?? null;
        $vendorCode = $errorInfo[1] ?? null;

        if ($errorInfo === null && $exception instanceof PDOException) {
            // A connection that fails has no error information, only a code that is one or the other.
            /** @var mixed $code */
            $code = $exception->getCode();
            if (is_string($code) && preg_match('/^[0-9A-Z]{5}$/', $code) === 1) {
                $sqlState = $code;
            } elseif (is_int($code) && $code !== 0) {
                $vendorCode = $code;
            }
        }

        $sqlState = is_string($sqlState) && $sqlState !== '' && $sqlState !== '00000' ? $sqlState : null;
        $vendorCode = is_int($vendorCode) || (is_string($vendorCode) && $vendorCode !== '') ? (string) $vendorCode : null;

        if ($system === DbAttributes::DB_SYSTEM_NAME_VALUE_POSTGRESQL) {
            return $sqlState ?? $vendorCode;
        }
        if ($system !== null && isset(self::SYSTEMS_WITH_VENDOR_CODES[$system])) {
            return $vendorCode ?? $sqlState;
        }
        if ($sqlState !== null && $vendorCode !== null) {
            return $sqlState . '/' . $vendorCode;
        }

        return $sqlState ?? $vendorCode;
    }
}
