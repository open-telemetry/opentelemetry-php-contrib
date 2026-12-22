<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

/**
 * A subclass of a subclass, which can override the same command method again.
 */
final class FakeRedisOfAnApplicationExtended extends FakeRedisOfAnApplication
{
}
