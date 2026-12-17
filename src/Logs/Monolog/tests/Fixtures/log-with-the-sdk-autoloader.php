<?php

/**
 * Logs one record through a handler that is given no configuration, and prints the names of the
 * record's attributes as JSON. Run in a process of its own, so that the SDK autoloader runs with
 * the environment of the test.
 */

declare(strict_types=1);

use Monolog\Logger;
use OpenTelemetry\Contrib\Logs\Monolog\Handler;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeFactory;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var ArrayObject<array-key, mixed> $storage what the exporter is given */
$storage = new ArrayObject();
$loggerProvider = new LoggerProvider(
    new SimpleLogRecordProcessor(new InMemoryExporter($storage)),
    new InstrumentationScopeFactory(Attributes::factory()),
);

$logger = new Logger('test');
$logger->pushHandler(new Handler($loggerProvider, 200));
$logger->info('hello', ['foo' => 'bar']);

$record = $storage[0] ?? null;
if (!$record instanceof ReadableLogRecord) {
    fwrite(STDERR, 'No record was exported');
    exit(1);
}

echo json_encode(array_keys($record->getAttributes()->toArray()));
