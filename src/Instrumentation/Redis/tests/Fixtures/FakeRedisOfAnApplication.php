<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

/**
 * A client of an application's own, built on the fake one. A subclass can override a command method,
 * and the hooks of that method run for the override too.
 */
class FakeRedisOfAnApplication extends FakeRedis
{
}
