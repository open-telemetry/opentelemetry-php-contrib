<?php

/**
 * Run in a process of its own, with no OTEL_* variable in its environment, so that only
 * InMemorySdk::boot() can have loaded the SDK. Prints the number of spans exported to memory.
 *
 * Usage: php export-a-span.php [boot]
 */

declare(strict_types=1);

use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Common\Export\InMemoryStorageManager;
use OpenTelemetry\TestUtils\InMemorySdk;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (($argv[1] ?? null) === 'boot') {
    InMemorySdk::boot();
}

Globals::tracerProvider()->getTracer('test')->spanBuilder('one')->startSpan()->end();

echo count(InMemoryStorageManager::spans());
