<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Unit;

use ArrayObject;
use Closure;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\PDOConfiguration;
use OpenTelemetry\Contrib\Instrumentation\PDO\PDOInstrumentation;
use OpenTelemetry\Contrib\SqlCommenter\SqlCommenter;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\Tests\Instrumentation\PDO\Fixtures\StubPDO;
use OpenTelemetry\TestUtils\TestState;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

/**
 * Registers the instrumentation with a configuration of the test's own, and calls its hooks as the
 * extension would.
 */
final class PDOInstrumentationTest extends TestCase
{
    // The connections these tests make are instrumented too, and those spans are not for the next test.
    use TestState;

    /** @var array<string, array{?Closure, ?Closure}> */
    private array $hooks = [];
    /** @var ArrayObject<int, ImmutableSpan> */
    private ArrayObject $spans;

    public function test_hooks_are_registered(): void
    {
        $this->register(new PDOConfiguration());

        $expected = ['PDO::__construct', 'PDO::query', 'PDO::exec', 'PDO::prepare', 'PDO::beginTransaction', 'PDO::commit', 'PDO::rollBack', 'PDOStatement::execute', 'PDOStatement::fetchAll'];
        if (method_exists(PDO::class, 'connect')) {
            $expected[] = 'PDO::connect';
        }
        $hooked = array_keys($this->hooks);
        sort($expected);
        sort($hooked);

        $this->assertSame($expected, $hooked);
    }

    public function test_nothing_is_registered_when_disabled(): void
    {
        $this->register(new PDOConfiguration(enabled: false));

        $this->assertSame([], $this->hooks);
    }

    public function test_registers_without_a_configuration(): void
    {
        $this->register(null);

        $this->assertNotSame([], $this->hooks);
    }

    public function test_fetch_all_span_has_no_query_text_by_default(): void
    {
        $this->register(new PDOConfiguration());

        $this->assertNull($this->fetchAll()->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
    }

    public function test_fetch_all_span_has_query_text_when_asked_for(): void
    {
        $this->register(new PDOConfiguration(distributeStatementToLinkedSpans: true));

        $span = $this->fetchAll();
        $this->assertSame('PDOStatement::fetchAll', $span->getName());
        $this->assertSame('SELECT 1 WHERE 1 = ?', $span->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
        $this->assertNull($span->getAttributes()->get(DbAttributes::DB_QUERY_SUMMARY));
        $this->assertCount(1, $span->getLinks());
    }

    public function test_post_hook_without_a_span_does_nothing(): void
    {
        $this->register(new PDOConfiguration());

        $this->post('PDO::commit', new PDO('sqlite::memory:'), [], true);

        $this->assertCount(0, $this->spans);
    }

    /**
     * A connection with no database is named by its server, and one with neither by its system.
     */
    #[DataProvider('names')]
    public function test_span_is_named_by_what_is_known(?string $driver, ?string $dsn, string $method, array $params, string $name): void
    {
        $this->register(new PDOConfiguration());
        $pdo = new StubPDO($driver);
        if ($dsn !== null) {
            $this->pre('PDO::__construct', $pdo, [$dsn]);
            $this->post('PDO::__construct', $pdo, [$dsn]);
        }

        $this->pre($method, $pdo, $params);
        $this->post($method, $pdo, $params, true);

        $this->assertSame($name, $this->lastSpan()->getName());
    }

    public static function names(): iterable
    {
        yield 'operation and database' => ['mysql', 'mysql:host=db.example;port=3307;dbname=shop', 'PDO::beginTransaction', [], 'BEGIN shop'];
        yield 'operation and server' => ['mysql', 'mysql:host=db.example;port=3307', 'PDO::beginTransaction', [], 'BEGIN db.example:3307'];
        yield 'operation and server on its default port' => ['mysql', 'mysql:host=db.example;port=3306', 'PDO::commit', [], 'COMMIT db.example'];
        yield 'operation alone' => ['mysql', 'mysql:charset=utf8mb4', 'PDO::rollBack', [], 'ROLLBACK'];
        yield 'query with a summary' => ['mysql', 'mysql:host=db.example', 'PDO::exec', ['DELETE FROM carts'], 'DELETE carts'];
        yield 'query without a summary, and a database' => ['mysql', 'mysql:host=db.example;dbname=shop', 'PDO::exec', [''], 'shop'];
        yield 'query without a summary, and a server' => ['mysql', 'mysql:host=db.example;port=3307', 'PDO::exec', [''], 'db.example:3307'];
        yield 'query without a summary, and a system' => ['pgsql', 'pgsql:', 'PDO::exec', [''], 'postgresql'];
        yield 'query that is not a string' => ['pgsql', 'pgsql:', 'PDO::exec', [], 'postgresql'];
        yield 'connection that is not known' => ['odbc', null, 'PDO::exec', [''], 'other_sql'];
        yield 'connection that does not give its driver' => [null, null, 'PDO::exec', [''], 'other_sql'];
    }

    /**
     * @param array{string, int|string|null, string|null} $error
     */
    #[DataProvider('statusCodes')]
    public function test_status_code_of_a_query_that_fails(string $driver, array $error, string $statusCode): void
    {
        $this->register(new PDOConfiguration());
        $pdo = new StubPDO($driver, null, $error);
        $this->pre('PDO::__construct', $pdo, [$driver . ':']);
        $this->post('PDO::__construct', $pdo, [$driver . ':']);

        $this->pre('PDO::exec', $pdo, ['DELETE FROM carts']);
        $this->post('PDO::exec', $pdo, ['DELETE FROM carts'], false);

        $span = $this->lastSpan();
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame($statusCode, $span->getAttributes()->get(DbAttributes::DB_RESPONSE_STATUS_CODE));
        $this->assertSame($statusCode, $span->getAttributes()->get(ErrorAttributes::ERROR_TYPE));
    }

    public static function statusCodes(): iterable
    {
        yield 'SQLSTATE for PostgreSQL' => ['pgsql', ['42P01', 7, 'ERROR: relation "carts" does not exist'], '42P01'];
        yield 'the code of the driver for PostgreSQL without SQLSTATE' => ['pgsql', ['', 7, 'no connection to the server'], '7'];
        yield 'the code of the server for MySQL' => ['mysql', ['42S02', 1146, "Table 'shop.carts' doesn't exist"], '1146'];
        yield 'SQLSTATE for MySQL without a code' => ['mysql', ['HY093', null, null], 'HY093'];
        yield 'both for a database that is not known' => ['odbc', ['42S02', 208, 'Invalid object name'], '42S02/208'];
        yield 'SQLSTATE alone for a database that is not known' => ['odbc', ['42S02', null, null], '42S02'];
    }

    /**
     * A connection that fails has no error information, only the code of its exception.
     */
    #[DataProvider('connectionErrors')]
    public function test_status_code_of_a_connection_that_fails(string $dsn, int|string $code, ?string $statusCode): void
    {
        $this->register(new PDOConfiguration());
        $exception = new class('could not connect', $code) extends PDOException {
            public function __construct(string $message, int|string $code)
            {
                parent::__construct($message);
                // As PDO does: the code of a PDOException can be a string.
                $this->code = $code;
            }
        };
        $pdo = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();

        $this->pre('PDO::__construct', $pdo, [$dsn]);
        $this->post('PDO::__construct', $pdo, [$dsn], null, $exception);

        $span = $this->lastSpan();
        $this->assertSame('PDO::__construct', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('db.example', $span->getAttributes()->get(ServerAttributes::SERVER_ADDRESS));
        $this->assertSame($statusCode, $span->getAttributes()->get(DbAttributes::DB_RESPONSE_STATUS_CODE));
        // The class of what was thrown, whatever its code.
        $this->assertSame($exception::class, $span->getAttributes()->get(ErrorAttributes::ERROR_TYPE));
    }

    public static function connectionErrors(): iterable
    {
        yield 'SQLSTATE' => ['pgsql:host=db.example', '08006', '08006'];
        yield 'the code of the server' => ['mysql:host=db.example', 2002, '2002'];
        yield 'no code' => ['mysql:host=db.example', 0, null];
        yield 'a code that is neither' => ['mysql:host=db.example', 'refused', null];
    }

    /**
     * The comment is in the query that is sent and, when asked for, in the text that is reported.
     * The literals are in the first and not in the second.
     */
    public function test_sql_comment_is_reported_when_asked_for(): void
    {
        if (!class_exists(SqlCommenter::class)) {
            $this->markTestSkipped('open-telemetry/opentelemetry-sqlcommenter is not installed');
        }
        $this->register(new PDOConfiguration());
        $pdo = new StubPDO('mysql');
        $this->pre('PDO::__construct', $pdo, ['mysql:host=db.example']);
        $this->post('PDO::__construct', $pdo, ['mysql:host=db.example']);
        $sql = "SELECT * FROM carts WHERE owner = 'secret'";

        $_SERVER['OTEL_PHP_SQLCOMMENTER_ATTRIBUTE'] = 'true';

        try {
            $replaced = $this->pre('PDO::query', $pdo, [$sql]);
        } finally {
            unset($_SERVER['OTEL_PHP_SQLCOMMENTER_ATTRIBUTE']);
        }
        $this->post('PDO::query', $pdo, [$sql], false);

        $this->assertIsArray($replaced);
        $sent = $replaced[0] ?? null;
        $this->assertIsString($sent);
        $this->assertStringStartsWith($sql, $sent);
        $text = $this->lastSpan()->getAttributes()->get(DbAttributes::DB_QUERY_TEXT);
        $this->assertSame('SELECT * FROM carts WHERE owner = ?' . substr($sent, strlen($sql)), $text);
    }

    private function lastSpan(): ImmutableSpan
    {
        $span = $this->spans[count($this->spans) - 1] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }

    /**
     * Prepares a statement and fetches its rows, through the hooks.
     */
    private function fetchAll(): ImmutableSpan
    {
        $pdo = new PDO('sqlite::memory:');
        $this->pre('PDO::__construct', $pdo, ['sqlite::memory:']);
        $this->post('PDO::__construct', $pdo, ['sqlite::memory:']);

        $sql = 'SELECT 1 WHERE 1 = ?';
        $this->pre('PDO::prepare', $pdo, [$sql]);
        $statement = $pdo->prepare($sql);
        $this->assertInstanceOf(PDOStatement::class, $statement);
        $this->post('PDO::prepare', $pdo, [$sql], $statement);

        $this->pre('PDOStatement::fetchAll', $statement);
        $this->post('PDOStatement::fetchAll', $statement, [], []);

        $this->assertCount(3, $this->spans);
        $span = $this->spans[2];
        $this->assertInstanceOf(ImmutableSpan::class, $span);
        $this->assertSame('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));

        return $span;
    }

    private function register(?PDOConfiguration $configuration): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spans */
        $spans = new ArrayObject();
        $this->spans = $spans;
        $this->hooks = [];

        $hooks = &$this->hooks;
        $hookManager = new class($hooks) implements HookManagerInterface {
            /** @param array<string, array{?Closure, ?Closure}> $hooks */
            public function __construct(private array &$hooks)
            {
            }

            #[\Override]
            public function hook(?string $class, string $function, ?Closure $preHook = null, ?Closure $postHook = null): void
            {
                $this->hooks[$class . '::' . $function] = [$preHook, $postHook];
            }
        };
        $properties = new class($configuration) implements ConfigProperties {
            public function __construct(private readonly ?PDOConfiguration $configuration)
            {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return $id === PDOConfiguration::class ? $this->configuration : null;
            }
        };

        (new PDOInstrumentation())->register(
            $hookManager,
            $properties,
            new InstrumentationContext(tracerProvider: new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($this->spans)))),
        );
    }

    /**
     * @return mixed what the hook returns, which is the parameters it replaces
     */
    private function pre(string $method, object $target, array $params = []): mixed
    {
        [$class, $function] = explode('::', $method);
        $hook = $this->hooks[$method][0] ?? null;
        $this->assertNotNull($hook);

        return $hook($target, $params, $class, $function, '/app/index.php', 12);
    }

    private function post(string $method, object $target, array $params = [], mixed $result = null, ?Throwable $exception = null): void
    {
        $hook = $this->hooks[$method][1] ?? null;
        $this->assertNotNull($hook);
        $hook($target, $params, $result, $exception);
    }
}
