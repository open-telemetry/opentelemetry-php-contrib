<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function preg_replace;
use function str_starts_with;
use function strrpos;
use function substr;

/**
 * The server a client is configured to talk to.
 */
final class Endpoint
{
    public readonly ?string $address;

    /**
     * @param string|null $address `server.address`: the configured host, or the path of a Unix socket
     * @param int|null $port `server.port`: the configured port. Left off the span when it is Redis's default.
     * @param string|null $database `db.namespace`: the index of the selected database, when it is known for certain
     */
    public function __construct(
        ?string $address = null,
        public readonly ?int $port = null,
        public readonly ?string $database = null,
    ) {
        $this->address = $address === null ? null : self::withoutCredentials($address);
    }

    /**
     * `server.address` must not contain credentials. A client can be given its server as a URI, so
     * the scheme and anything before an `@` are dropped, leaving the host or the socket's path.
     * A socket's path has no credentials, and can itself contain an `@`. phpredis and Relay also
     * take a socket as `unix:` followed by its path, without the slashes of a URI.
     */
    private static function withoutCredentials(string $address): ?string
    {
        $address = preg_replace('#^(?:[a-z][a-z0-9+.-]*://|unix:(?=/))#i', '', $address) ?? $address;
        $at = str_starts_with($address, '/') ? false : strrpos($address, '@');
        if ($at !== false) {
            $address = substr($address, $at + 1);
        }

        return $address === '' ? null : $address;
    }
}
