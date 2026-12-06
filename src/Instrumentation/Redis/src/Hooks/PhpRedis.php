<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis\Hooks;

use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use OpenTelemetry\Contrib\Instrumentation\Redis\Endpoint;
use Redis;
use function str_starts_with;

/**
 * Instruments the phpredis extension (`ext-redis`).
 *
 * SPI only loads this hook when the extension is installed.
 */
#[ExtensionDependency('redis', '^5.3 || ^6.0')]
final class PhpRedis extends PhpRedisApi
{
    #[\Override]
    protected function clientClass(): string
    {
        return Redis::class;
    }

    #[\Override]
    protected function mode(object $client): int
    {
        return $client instanceof Redis ? $client->getMode() : self::ATOMIC;
    }

    #[\Override]
    protected function lastError(object $client): ?string
    {
        return $client instanceof Redis ? $client->getLastError() : null;
    }

    #[\Override]
    protected function endpoint(object $client): ?Endpoint
    {
        if (!$client instanceof Redis) {
            return null;
        }

        $host = $client->getHost();
        if ($host === '') {
            return null;
        }

        $isSocket = str_starts_with($host, '/') || str_starts_with($host, 'unix:');

        return new Endpoint($host, $isSocket ? null : $client->getPort(), (string) $client->getDbNum());
    }
}
