<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Psr3\tests\Unit;

use ArrayObject;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\Contrib\Instrumentation\Psr3\Psr3Instrumentation;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeFactory;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionProperty;

class Psr3InstrumentationTest extends TestCase
{
    private ReflectionProperty $mode;

    public function setUp(): void
    {
        $this->mode = new ReflectionProperty(Psr3Instrumentation::class, 'mode');
        $this->mode->setAccessible(true);
        $this->mode->setValue(null, Psr3Instrumentation::MODE_EXPORT);
    }

    public function tearDown(): void
    {
        $this->mode->setValue(null, Psr3Instrumentation::MODE_INJECT);
    }

    public function test_export_mode_emits_one_record_for_a_log_call(): void
    {
        /** @var ArrayObject<array-key, mixed> $records */
        $records = new ArrayObject();
        $loggerProvider = new LoggerProvider(
            new SimpleLogRecordProcessor(new InMemoryExporter($records)),
            new InstrumentationScopeFactory(Attributes::factory()),
        );
        $configuration = Configurator::create()
            ->withLoggerProvider($loggerProvider)
            ->activate();
        $span = (new TracerProvider())->getTracer('phpunit')->spanBuilder('root')->startSpan();
        $scope = $span->activate();

        try {
            $this->createMock(LoggerInterface::class)->log(LogLevel::WARNING, 'export test', ['foo' => 'bar']);
        } finally {
            $scope->detach();
            $span->end();
            $configuration->detach();
        }

        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertInstanceOf(ReadableLogRecord::class, $record);
        $this->assertSame('export test', $record->getBody());
        $this->assertSame(Severity::WARN->value, $record->getSeverityNumber());
        $this->assertSame($span->getContext()->getTraceId(), $record->getSpanContext()?->getTraceId());
        $this->assertSame('bar', $record->getAttributes()->get('foo'));
    }
}
