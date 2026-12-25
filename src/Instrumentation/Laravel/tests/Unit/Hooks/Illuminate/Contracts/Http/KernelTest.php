<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Unit\Hooks\Illuminate\Contracts\Http;

use Illuminate\Http\Request;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer\DefaultSanitizer;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Illuminate\Contracts\Http\Kernel;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UriInterface;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

class KernelTest extends TestCase
{
    public function test_http_method_is_null_for_an_invalid_override(): void
    {
        $request = Request::create('/', 'POST');
        $request->headers->set('X-HTTP-Method-Override', 'P@TCH');

        $this->assertNull($this->invokeGuard('httpMethod', $request));
    }

    public function test_http_method_is_the_request_method(): void
    {
        $this->assertSame('POST', $this->invokeGuard('httpMethod', Request::create('/', 'POST')));
    }

    public function test_sanitize_returns_the_sanitized_uri(): void
    {
        $uri = $this->invokeSanitize(new DefaultSanitizer(), 'https://user:pass@example.com:8443/path?sig=abc');

        $this->assertSame('https://REDACTED:REDACTED@example.com:8443/path?sig=REDACTED', (string) $uri);
    }

    public function test_sanitize_is_null_when_the_sanitizer_fails(): void
    {
        $sanitizer = new class() implements UriSanitizer {
            #[\Override]
            public function sanitize(UriInterface $uri): UriInterface
            {
                throw new RuntimeException('Cannot sanitize.');
            }
        };

        $this->assertNull($this->invokeSanitize($sanitizer, 'https://example.com/path?sig=abc'));
    }

    public function test_sanitize_is_null_for_a_url_that_cannot_be_parsed(): void
    {
        $this->assertNull($this->invokeSanitize(new DefaultSanitizer(), 'http:///example.com'));
    }

    private function invokeSanitize(UriSanitizer $sanitizer, string $url): ?UriInterface
    {
        $kernel = new Kernel();
        $reflectionMethod = new ReflectionMethod(Kernel::class, 'sanitize');

        /** @var ?UriInterface */
        return $reflectionMethod->invoke($kernel, $sanitizer, $url);
    }

    private function invokeGuard(string $method, Request $request): ?string
    {
        $kernel = (new ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        $reflectionMethod = new ReflectionMethod(Kernel::class, $method);

        /** @var ?string */
        return $reflectionMethod->invoke($kernel, $request);
    }
}
