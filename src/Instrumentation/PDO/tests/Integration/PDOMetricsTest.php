<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Integration;

use ArrayObject;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeFactory;
use OpenTelemetry\SDK\Common\InstrumentationScope\Configurator as ScopeConfigurator;
use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\Data\HistogramDataPoint;
use OpenTelemetry\SDK\Metrics\Data\Metric;
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use OpenTelemetry\SDK\Metrics\MeterConfig;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as InMemoryMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Metrics\StalenessHandler\ImmediateStalenessHandlerFactory;
use OpenTelemetry\SDK\Metrics\View\CriteriaViewRegistry;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Metrics\DbMetrics;
use OpenTelemetry\Tests\Instrumentation\PDO\Integration\Fixtures\PdoSubclass;
use OpenTelemetry\Tests\Instrumentation\PDO\Integration\Fixtures\StatementSubclass;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

class PDOMetricsTest extends TestCase
{
    /** @var ArrayObject<array-key, mixed> */
    private ArrayObject $spans;
    private InMemoryMetricExporter $metricExporter;
    private ExportingReader $metricReader;
    private ?ScopeInterface $scope = null;

    public function setUp(): void
    {
        $this->spans = new ArrayObject();
        $this->metricExporter = new InMemoryMetricExporter(temporality: Temporality::DELTA);
        $this->metricReader = new ExportingReader($this->metricExporter);
    }

    public function tearDown(): void
    {
        $this->scope?->detach();
    }

    private function activate(
        ?ScopeConfigurator $meterConfigurator = null,
        bool $sampled = true,
        bool $metrics = true,
        ?MeterProviderInterface $meterProvider = null,
    ): void {
        $this->scope?->detach();

        $tracerProvider = new TracerProvider(
            new SimpleSpanProcessor(new InMemoryExporter($this->spans)),
            $sampled ? null : new AlwaysOffSampler(),
        );
        $configurator = Configurator::create()->withTracerProvider($tracerProvider);

        if ($meterProvider !== null) {
            $configurator = $configurator->withMeterProvider($meterProvider);
        } elseif ($metrics) {
            $builder = MeterProvider::builder()->addReader($this->metricReader);
            if ($meterConfigurator !== null) {
                $builder->setConfigurator($meterConfigurator);
            }
            $configurator = $configurator->withMeterProvider($builder->build());
        }

        $this->scope = $configurator->activate();
    }

    private function createDB(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE technology (id INTEGER PRIMARY KEY, name VARCHAR(25) NOT NULL)');

        return $db;
    }

    private function durationMetric(): ?Metric
    {
        $this->metricReader->collect();
        $found = null;
        /** @var Metric $metric */
        foreach ($this->metricExporter->collect(true) as $metric) {
            if ($metric->name === DbMetrics::DB_CLIENT_OPERATION_DURATION) {
                $found = $metric;
            }
        }

        return $found;
    }

    /**
     * @return list<HistogramDataPoint>
     */
    private function durationPoints(): array
    {
        $metric = $this->durationMetric();
        if ($metric === null) {
            return [];
        }
        $this->assertInstanceOf(Histogram::class, $metric->data);
        $points = [];
        foreach ($metric->data->dataPoints as $point) {
            $points[] = $point;
        }

        return $points;
    }

    private function lastSpan(string $name): ImmutableSpan
    {
        $found = null;
        foreach ($this->spans as $span) {
            if ($span instanceof ImmutableSpan && $span->getName() === $name) {
                $found = $span;
            }
        }
        $this->assertNotNull($found, "no {$name} span");

        return $found;
    }

    private static function spanSeconds(ImmutableSpan $span): float
    {
        return ($span->getEndEpochNanos() - $span->getStartEpochNanos()) / 1_000_000_000;
    }

    public function test_query_records_operation_duration(): void
    {
        $this->activate();
        $db = $this->createDB();
        $this->durationPoints();

        $db->query('SELECT * FROM technology');

        $metric = $this->durationMetric();
        $this->assertNotNull($metric);
        $this->assertSame('s', $metric->unit);
        $this->assertInstanceOf(Histogram::class, $metric->data);
        $points = [];
        foreach ($metric->data->dataPoints as $point) {
            $points[] = $point;
        }
        $this->assertCount(1, $points);
        $this->assertSame(1, $points[0]->count);
        $this->assertSame([0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1, 5, 10], $points[0]->explicitBounds);
        $this->assertSame(
            [
                DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                DbAttributes::DB_NAMESPACE => 'memory',
            ],
            $points[0]->attributes->toArray(),
        );
        $this->assertEqualsWithDelta(self::spanSeconds($this->lastSpan('PDO::query')), $points[0]->sum, 1e-9);
    }

    public function test_query_exec_and_execute_are_recorded(): void
    {
        $this->activate();
        $db = $this->createDB();
        $this->durationPoints();

        $db->exec("INSERT INTO technology (name) VALUES ('PHP')");
        $db->query('SELECT * FROM technology');
        $statement = $db->prepare('SELECT * FROM technology');
        $statement->execute();
        $statement->fetchAll();
        $db->beginTransaction();
        $db->commit();
        $db->beginTransaction();
        $db->rollBack();

        $points = $this->durationPoints();
        $this->assertCount(1, $points);
        $this->assertSame(3, $points[0]->count);
    }

    public function test_execute_on_untracked_statement_is_not_recorded(): void
    {
        $this->activate();
        $db = $this->createDB();
        $statement = $db->query('SELECT * FROM technology');
        $this->durationPoints();

        $statement->execute();

        $this->assertSame([], $this->durationPoints());
    }

    public function test_failed_query_records_error_type(): void
    {
        $this->activate();
        $db = $this->createDB();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->durationPoints();

        try {
            $db->query('SELECT * FROM missing');
            $this->fail('expected PDOException');
        } catch (PDOException) {
        }

        $points = $this->durationPoints();
        $this->assertCount(1, $points);
        $this->assertSame(
            [
                DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                DbAttributes::DB_NAMESPACE => 'memory',
                DbAttributes::DB_RESPONSE_STATUS_CODE => '1',
                ErrorAttributes::ERROR_TYPE => '1',
            ],
            $points[0]->attributes->toArray(),
        );
    }

    public function test_unsampled_operation_is_recorded(): void
    {
        $this->activate(sampled: false);
        $db = $this->createDB();
        $this->durationPoints();

        $db->query('SELECT * FROM technology');

        $this->assertCount(0, $this->spans);
        $points = $this->durationPoints();
        $this->assertCount(1, $points);
        $this->assertSame(1, $points[0]->count);
    }

    public function test_disabled_meter_records_nothing(): void
    {
        $this->activate(
            ScopeConfigurator::meter()->with(
                static fn (MeterConfig $config) => $config->setDisabled(true),
                name: 'io.opentelemetry.contrib.php.pdo',
            ),
        );
        $db = $this->createDB();

        $db->query('SELECT * FROM technology');

        $this->assertSame([], $this->durationPoints());
    }

    public function test_meter_provider_set_after_first_query_records(): void
    {
        $this->activate(metrics: false);
        $db = $this->createDB();
        $db->query('SELECT * FROM technology');

        $this->activate();
        $db->query('SELECT * FROM technology');

        $points = $this->durationPoints();
        $this->assertCount(1, $points);
        $this->assertSame(1, $points[0]->count);
    }

    public function test_nested_operations_each_record_their_own_duration(): void
    {
        $this->activate();
        $innerFile = tempnam(sys_get_temp_dir(), 'pdo-metrics');
        $this->assertIsString($innerFile);

        try {
            $inner = new PDO('sqlite:' . $innerFile);
            /** @psalm-suppress UndefinedMethod */
            $db = method_exists(PDO::class, 'connect') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
            $callback = static function () use ($inner): int {
                usleep(1000);
                $inner->query('SELECT 1');
                usleep(1000);

                return 1;
            };
            if (method_exists($db, 'createFunction')) {
                $db->createFunction('nested', $callback);
            } else {
                /** @psalm-suppress UndefinedMethod */
                $db->sqliteCreateFunction('nested', $callback);
            }
            $this->durationPoints();
            $this->spans->exchangeArray([]);

            $db->query('SELECT nested()');

            $byNamespace = [];
            foreach ($this->durationPoints() as $point) {
                $byNamespace[$point->attributes->get(DbAttributes::DB_NAMESPACE)] = $point;
            }
            $spansByNamespace = [];
            /** @var ImmutableSpan $span */
            foreach ($this->spans as $span) {
                $spansByNamespace[$span->getAttributes()->get(DbAttributes::DB_NAMESPACE)] = $span;
            }

            $this->assertCount(2, $byNamespace);
            $this->assertEqualsWithDelta(self::spanSeconds($spansByNamespace['memory']), $byNamespace['memory']->sum, 1e-9);
            $this->assertEqualsWithDelta(self::spanSeconds($spansByNamespace[$innerFile]), $byNamespace[$innerFile]->sum, 1e-9);
            $this->assertGreaterThan($byNamespace[$innerFile]->sum, $byNamespace['memory']->sum);
        } finally {
            unlink($innerFile);
        }
    }

    public function test_subclass_overrides_are_recorded_once(): void
    {
        $this->activate();
        $db = new PdoSubclass('sqlite::memory:');
        $db->exec('CREATE TABLE technology (id INTEGER PRIMARY KEY, name VARCHAR(25) NOT NULL)');
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [StatementSubclass::class]);
        $this->durationPoints();

        $db->exec("INSERT INTO technology (name) VALUES ('PHP')");
        $db->query('SELECT * FROM technology');
        $statement = $db->prepare('SELECT * FROM technology');
        $this->assertInstanceOf(StatementSubclass::class, $statement);
        $statement->execute();

        $points = $this->durationPoints();
        $this->assertCount(1, $points);
        $this->assertSame(3, $points[0]->count);
    }

    /**
     * @dataProvider errorModesWithoutExceptions
     */
    public function test_failure_without_exception_records_error_type(int $errorMode): void
    {
        $this->activate();
        $db = $this->createDB();
        $db->setAttribute(PDO::ATTR_ERRMODE, $errorMode);
        $statement = $db->prepare('INSERT INTO technology (id, name) VALUES (1, NULL)');
        $this->assertNotFalse($statement);
        $this->durationPoints();

        $this->assertFalse(@$db->query('SELECT * FROM missing'));
        $this->assertFalse(@$db->exec('DELETE FROM missing'));
        $this->assertFalse(@$statement->execute());

        $byStatusCode = [];
        foreach ($this->durationPoints() as $point) {
            $byStatusCode[$point->attributes->get(DbAttributes::DB_RESPONSE_STATUS_CODE)] = $point;
        }
        ksort($byStatusCode);
        $this->assertSame(['1', '19'], array_map('strval', array_keys($byStatusCode)));
        $this->assertSame(2, $byStatusCode['1']->count);
        $this->assertSame('1', $byStatusCode['1']->attributes->get(ErrorAttributes::ERROR_TYPE));
        $this->assertSame(1, $byStatusCode['19']->count);
        $this->assertSame('19', $byStatusCode['19']->attributes->get(ErrorAttributes::ERROR_TYPE));
    }

    /**
     * @return array<string, array{int}>
     */
    public function errorModesWithoutExceptions(): array
    {
        return [
            'silent' => [PDO::ERRMODE_SILENT],
            'warning' => [PDO::ERRMODE_WARNING],
        ];
    }

    public function test_records_with_immediate_staleness(): void
    {
        $this->activate(meterProvider: new MeterProvider(
            null,
            ResourceInfoFactory::emptyResource(),
            Clock::getDefault(),
            Attributes::factory(),
            new InstrumentationScopeFactory(Attributes::factory()),
            [$this->metricReader],
            new CriteriaViewRegistry(),
            null,
            new ImmediateStalenessHandlerFactory(),
        ));
        $db = $this->createDB();
        $this->durationPoints();

        $db->query('SELECT * FROM technology');

        $points = $this->durationPoints();
        $this->assertCount(1, $points);
        $this->assertSame(1, $points[0]->count);
    }

    public function test_exemplar_links_to_the_operation_span(): void
    {
        $this->activate();
        $db = $this->createDB();
        $this->durationPoints();

        $db->query('SELECT * FROM technology');

        $points = $this->durationPoints();
        $this->assertCount(1, $points);
        $spanIds = [];
        foreach ($points[0]->exemplars as $exemplar) {
            $spanIds[] = $exemplar->spanId;
        }
        $this->assertSame([$this->lastSpan('PDO::query')->getSpanId()], $spanIds);
    }
}
