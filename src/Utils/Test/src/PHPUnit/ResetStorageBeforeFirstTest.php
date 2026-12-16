<?php

declare(strict_types=1);

namespace OpenTelemetry\TestUtils\PHPUnit;

use OpenTelemetry\TestUtils\InMemorySdk;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;

/**
 * Drops what was exported while the tests were collected, for instance by a data provider.
 *
 * @internal
 */
final class ResetStorageBeforeFirstTest implements ExecutionStartedSubscriber
{
    #[\Override]
    public function notify(ExecutionStarted $event): void
    {
        InMemorySdk::reset();
    }
}
