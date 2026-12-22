<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

use Redis;

/**
 * A value that sends a command when phpredis serializes it, from within the command that stores it.
 */
final class UsesRedisWhenSerialized
{
    public function __construct(private readonly Redis $redis)
    {
    }

    public function __serialize(): array
    {
        $this->redis->get('inner');

        return [];
    }

    public function __unserialize(array $data): void
    {
    }
}
