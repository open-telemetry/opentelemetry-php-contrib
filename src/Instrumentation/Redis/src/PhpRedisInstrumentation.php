<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use Redis;
use function str_starts_with;

/**
 * Instruments the phpredis extension (`ext-redis`).
 *
 * SPI only loads this class when the extension is installed, with `ext-opentelemetry`.
 */
#[ExtensionDependency('opentelemetry', '^1.0')]
#[ExtensionDependency('redis', '^5.3 || ^6.0')]
final class PhpRedisInstrumentation extends PhpRedisApiInstrumentation
{
    #[\Override]
    protected function name(): string
    {
        return 'phpredis';
    }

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
        // Asking a client that is not connected for its host can connect it.
        if (!$client instanceof Redis || !$client->isConnected()) {
            return null;
        }

        // Not a string until the client is connected, whatever the extension's stubs say.
        /** @psalm-suppress RedundantCast */
        $host = (string) $client->getHost();
        $isSocket = str_starts_with($host, '/') || str_starts_with($host, 'unix:');

        return $host === '' ? null : new Endpoint($host, $isSocket ? null : $client->getPort(), (string) $client->getDbNum());
    }
}
