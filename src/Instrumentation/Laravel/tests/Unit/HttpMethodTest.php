<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Unit;

use OpenTelemetry\Contrib\Instrumentation\Laravel\HttpMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @psalm-suppress UnusedClass */
class HttpMethodTest extends TestCase
{
    #[DataProvider('methods')]
    public function test_it_reports_the_method(string $method, string $normalized, ?string $original, string $spanName): void
    {
        $this->assertSame($normalized, HttpMethod::normalize($method));
        $this->assertSame($original, HttpMethod::original($method));
        $this->assertSame($spanName, HttpMethod::forSpanName($method));
    }

    /**
     * @return iterable<string, array{string, string, ?string, string}>
     * @psalm-suppress PossiblyUnusedMethod
     */
    public static function methods(): iterable
    {
        yield 'known' => ['GET', 'GET', null, 'GET'];
        yield 'known, in lower case' => ['patch', 'PATCH', 'patch', 'PATCH'];
        yield 'not known' => ['PURGE', '_OTHER', 'PURGE', 'HTTP'];
    }
}
