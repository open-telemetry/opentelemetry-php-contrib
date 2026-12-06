<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

use OpenTelemetry\Contrib\Instrumentation\Redis\Endpoint;
use OpenTelemetry\Contrib\Instrumentation\Redis\Hooks\PhpRedisApi;
use RuntimeException;

/**
 * The smallest hook for a client with the API of phpredis.
 */
final class FakeRedisHook extends PhpRedisApi
{
    #[\Override]
    protected function clientClass(): string
    {
        return FakeRedis::class;
    }

    #[\Override]
    protected function mode(object $client): int
    {
        return $client instanceof FakeRedis && $client->connected ? $client->getMode() : throw new RuntimeException('Not connected');
    }

    #[\Override]
    protected function lastError(object $client): ?string
    {
        return $client instanceof FakeRedis ? $client->getLastError() : null;
    }

    #[\Override]
    protected function endpoint(object $client): ?Endpoint
    {
        if (!$client instanceof FakeRedis) {
            return null;
        }

        return $client->connected
            ? new Endpoint('fake.example.com', 6380, '1')
            : throw new RuntimeException('Not connected');
    }
}
