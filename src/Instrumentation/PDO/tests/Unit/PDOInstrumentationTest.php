<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Unit;

use ArrayObject;
use Closure;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\PDOConfiguration;
use OpenTelemetry\Contrib\Instrumentation\PDO\PDOInstrumentation;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\TestUtils\TestState;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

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

    private function pre(string $method, object $target, array $params = []): void
    {
        [$class, $function] = explode('::', $method);
        $hook = $this->hooks[$method][0] ?? null;
        $this->assertNotNull($hook);
        $hook($target, $params, $class, $function, '/app/index.php', 12);
    }

    private function post(string $method, object $target, array $params = [], mixed $result = null): void
    {
        $hook = $this->hooks[$method][1] ?? null;
        $this->assertNotNull($hook);
        $hook($target, $params, $result, null);
    }
}
