<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Integration\Http;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Integration\TestCase;

/** @psalm-suppress UnusedClass */
class KernelTest extends TestCase
{
    public function test_query_string_redaction(): void
    {
        $this->app['router']->get('/redact', fn () => null);

        $this->call('GET', '/redact?secret=password&plain=sight');

        $span = $this->spanStorage[0];
        self::assertSame('GET /redact', $span->getName());
        self::assertSame('http://localhost/redact?plain=sight&secret=REDACTED', $span->getAttributes()->get(UrlAttributes::URL_FULL));
        self::assertSame('plain=sight&secret=REDACTED', $span->getAttributes()->get(UrlAttributes::URL_QUERY));
    }

    public function test_default_sanitizer_redacts_the_sensitive_query_parameters(): void
    {
        $this->app['router']->get('/redact', fn () => null);

        $this->call('GET', '/redact?sig=abc&plain=sight');

        $span = $this->spanStorage[0];
        self::assertSame('http://localhost/redact?plain=sight&sig=REDACTED', $span->getAttributes()->get(UrlAttributes::URL_FULL));
        self::assertSame('plain=sight&sig=REDACTED', $span->getAttributes()->get(UrlAttributes::URL_QUERY));
    }

    public function test_url_without_sensitive_values_is_reported_as_is(): void
    {
        $this->app['router']->get('/plain', fn () => null);

        $this->call('GET', 'http://localhost:8080/plain?b=2&a=1');

        $span = $this->spanStorage[0];
        self::assertSame('http://localhost:8080/plain?a=1&b=2', $span->getAttributes()->get(UrlAttributes::URL_FULL));
        self::assertSame('/plain', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertSame('a=1&b=2', $span->getAttributes()->get(UrlAttributes::URL_QUERY));
    }

    public function test_url_without_a_query_has_no_query_attribute(): void
    {
        $this->app['router']->get('/', fn () => null);

        $this->call('GET', '/');

        $span = $this->spanStorage[0];
        self::assertSame('http://localhost', $span->getAttributes()->get(UrlAttributes::URL_FULL));
        self::assertSame('/', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertFalse($span->getAttributes()->has(UrlAttributes::URL_QUERY));
    }

    public function test_query_is_sanitized_when_the_host_is_rejected(): void
    {
        $this->app['router']->get('/redact', fn () => null);

        // `Request::create()` always overwrites HTTP_HOST, so the header is forced onto the request.
        $request = Request::create('/redact?secret=password&plain=sight');
        $request->headers->set('HOST', 'evil host!.example.com');

        /** @psalm-suppress PossiblyNullReference */
        $this->app->make(HttpKernel::class)->handle($request);

        $span = $this->spanStorage[0];
        self::assertFalse($span->getAttributes()->has(UrlAttributes::URL_FULL));
        self::assertSame('/redact', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertSame('plain=sight&secret=REDACTED', $span->getAttributes()->get(UrlAttributes::URL_QUERY));
    }
}
