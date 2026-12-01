<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Integration\Http;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Integration\TestCase;

/** @psalm-suppress UnusedClass */
class ClientTest extends TestCase
{
    public function test_it_records_requests(): void
    {
        Http::fake([
            'ok.opentelemetry.io/*' => Http::response(status: 201),
            'missing.opentelemetry.io' => Http::response(status: 404),
            'redirect.opentelemetry.io' => Http::response(status: 302),
        ]);

        $response = Http::get('missing.opentelemetry.io');
        $span = $this->storage[0];
        self::assertEquals(404, $response->status());
        self::assertEquals('GET', $span->getName());
        self::assertEquals('missing.opentelemetry.io', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertEquals(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('404', $span->getAttributes()->get('error.type'));

        $response = Http::post('ok.opentelemetry.io/foo?param=bar');
        $span = $this->storage[1];
        self::assertEquals(201, $response->status());
        self::assertEquals('POST', $span->getName());
        self::assertEquals('ok.opentelemetry.io/foo', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertEquals(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        self::assertFalse($span->getAttributes()->has('error.type'));

        $response = Http::get('redirect.opentelemetry.io');
        $span = $this->storage[2];
        self::assertEquals(302, $response->status());
        self::assertEquals('GET', $span->getName());
        self::assertEquals('redirect.opentelemetry.io', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertEquals(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function test_it_records_connection_failures(): void
    {
        Http::fake(fn (Request $request) => new RejectedPromise(new ConnectException('Failure', $request->toPsrRequest())));

        try {
            Http::patch('/fail');
        } catch (\Exception) {
        }

        $span = $this->storage[0];
        self::assertEquals('PATCH', $span->getName());
        self::assertEquals('http://fail', $span->getAttributes()->get(UrlAttributes::URL_FULL));
        self::assertEquals(StatusData::create(StatusCode::STATUS_ERROR, 'Connection failed'), $span->getStatus());
        // The exception's class, or `_OTHER` on Laravel 10, where the event does not carry the exception.
        self::assertNotEmpty($span->getAttributes()->get('error.type'));
    }
}
