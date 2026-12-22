<?php

declare(strict_types=1);

namespace OpenTelemetry\TestUtils\PHPUnit;

use OpenTelemetry\TestUtils\InMemorySdk;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

/**
 * Stops what one test exported from being seen by the next.
 *
 * @internal
 */
final class ResetStorageAfterTest implements FinishedSubscriber
{
    #[\Override]
    public function notify(Finished $event): void
    {
        InMemorySdk::reset();
    }
}
