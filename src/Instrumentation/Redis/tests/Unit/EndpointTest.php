<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\Contrib\Instrumentation\Redis\Endpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EndpointTest extends TestCase
{
    /**
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/redis.md
     */
    #[DataProvider('addresses')]
    public function test_the_address_is_the_host_or_the_socket_alone(?string $given, ?string $expected): void
    {
        $this->assertSame($expected, (new Endpoint($given))->address);
    }

    public static function addresses(): iterable
    {
        yield 'a host' => ['redis.example.com', 'redis.example.com'];
        yield 'an address' => ['10.1.2.80', '10.1.2.80'];
        yield 'a socket' => ['/tmp/redis.sock', '/tmp/redis.sock'];
        yield 'a scheme' => ['tls://redis.example.com', 'redis.example.com'];
        yield 'a socket with a scheme' => ['unix:///tmp/redis.sock', '/tmp/redis.sock'];
        yield 'a socket with an @ in its path' => ['/tmp/redis@tenant.sock', '/tmp/redis@tenant.sock'];
        yield 'a socket with a scheme and an @ in its path' => ['unix:///tmp/redis@tenant.sock', '/tmp/redis@tenant.sock'];
        yield 'a socket after unix:' => ['unix:/run/redis.sock', '/run/redis.sock'];
        yield 'a socket after unix: with an @ in its path' => ['unix:/run/redis@6379.sock', '/run/redis@6379.sock'];
        yield 'a host named unix' => ['unix:6379', 'unix:6379'];
        yield 'a password' => [':hunter2@redis.example.com', 'redis.example.com'];
        yield 'a user and a password' => ['tls://user:hunter2@redis.example.com', 'redis.example.com'];
        yield 'a password with an @ in it' => ['user:p@ss@redis.example.com', 'redis.example.com'];
        yield 'nothing' => [null, null];
        yield 'an empty string' => ['', null];
    }
}
