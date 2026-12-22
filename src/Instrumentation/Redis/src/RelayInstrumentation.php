<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function is_int;
use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use Relay\Relay as RelayClient;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function substr;

/**
 * Instruments the Relay extension (`ext-relay`), which has the API of phpredis.
 *
 * Relay answers some reads from memory, without asking Redis. Those are reported like any other
 * command.
 *
 * SPI only loads this class when the extension is installed, with `ext-opentelemetry`.
 */
#[ExtensionDependency('opentelemetry', '^1.0')]
#[ExtensionDependency('relay', '*')]
final class RelayInstrumentation extends PhpRedisApiInstrumentation
{
    /**
     * Methods of Relay's own that are not commands: they are about the connection, the in-memory
     * cache and its events, and what Relay has counted.
     */
    private const NOT_COMMANDS = [
        'addallowpatterns', 'addignorepatterns', 'bytes', 'clearbytes', 'dispatchevents', 'endpointid',
        'getbytes', 'idletime', 'istracked', 'listen', 'onflushed', 'oninvalidated', 'option', 'pclose',
        'readtimeout', 'reconnect', 'socketid', 'timeout',
    ];

    /**
     * Methods for the commands of a Redis module are named after the module and the command, as
     * `ftSearch` is for `FT.SEARCH`. Each prefix is given with the module's name in a command.
     */
    private const MODULES = [
        'cms' => 'CMS',
        'ft' => 'FT',
        'json' => 'JSON',
    ];

    #[\Override]
    protected function name(): string
    {
        return 'relay';
    }

    #[\Override]
    protected function clientClass(): string
    {
        return RelayClient::class;
    }

    #[\Override]
    protected function notCommands(): array
    {
        return self::NOT_COMMANDS;
    }

    #[\Override]
    protected function commandOf(string $method): string
    {
        foreach (self::MODULES as $prefix => $module) {
            if (str_starts_with($method, $prefix) && strlen($method) > strlen($prefix)) {
                return $module . '.' . strtoupper(substr($method, strlen($prefix)));
            }
        }

        return parent::commandOf($method);
    }

    #[\Override]
    protected function mode(object $client): int
    {
        return $client instanceof RelayClient ? $client->getMode() : self::ATOMIC;
    }

    #[\Override]
    protected function lastError(object $client): ?string
    {
        return $client instanceof RelayClient ? $client->getLastError() : null;
    }

    #[\Override]
    protected function endpoint(object $client): ?Endpoint
    {
        // Asking a client that is not connected for its host can connect it.
        if (!$client instanceof RelayClient || !$client->isConnected()) {
            return null;
        }

        $host = (string) $client->getHost();
        $isSocket = str_starts_with($host, '/') || str_starts_with($host, 'unix:');
        $port = $isSocket ? null : $client->getPort();
        $database = $client->getDbNum();

        return $host === '' ? null : new Endpoint($host, is_int($port) ? $port : null, is_int($database) ? (string) $database : null);
    }
}
