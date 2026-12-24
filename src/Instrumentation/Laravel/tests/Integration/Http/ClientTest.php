<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Integration\Http;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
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
        /** @psalm-suppress PossiblyUndefinedMethod */
        self::assertEquals(404, $response->status());
        self::assertEquals('GET', $span->getName());
        self::assertEquals('missing.opentelemetry.io', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertEquals(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());

        $response = Http::post('ok.opentelemetry.io/foo?param=bar');
        $span = $this->storage[1];
        /** @psalm-suppress PossiblyUndefinedMethod */
        self::assertEquals(201, $response->status());
        self::assertEquals('POST', $span->getName());
        self::assertEquals('ok.opentelemetry.io/foo', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        self::assertEquals(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());

        $response = Http::get('redirect.opentelemetry.io');
        $span = $this->storage[2];
        /** @psalm-suppress PossiblyUndefinedMethod */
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
    }

    public function test_it_matches_spans_to_responses_for_concurrent_identical_requests(): void
    {
        Http::fake([
            'same.opentelemetry.io' => Http::sequence()
                ->push(status: 200)
                ->push(status: 500),
        ]);

        $responses = Http::pool(fn (Pool $pool) => [
            $pool->get('same.opentelemetry.io'),
            $pool->get('same.opentelemetry.io'),
        ]);

        self::assertEquals(200, $responses[0]->status());
        self::assertEquals(500, $responses[1]->status());

        self::assertCount(2, $this->storage);

        $firstSpan = $this->storage[0];
        $secondSpan = $this->storage[1];

        self::assertEquals(200, $firstSpan->getAttributes()->get(HttpAttributes::HTTP_RESPONSE_STATUS_CODE));
        self::assertEquals(StatusCode::STATUS_UNSET, $firstSpan->getStatus()->getCode());

        self::assertEquals(500, $secondSpan->getAttributes()->get(HttpAttributes::HTTP_RESPONSE_STATUS_CODE));
        self::assertEquals(StatusCode::STATUS_ERROR, $secondSpan->getStatus()->getCode());
    }

    public function test_it_ignores_response_with_no_matching_request(): void
    {
        $request = new Request(new Psr7Request('GET', 'http://untracked.opentelemetry.io'));
        $response = new Response(new Psr7Response(200));

        Event::dispatch(new ResponseReceived($request, $response));

        self::assertCount(0, $this->storage);
    }

    public function test_it_ignores_connection_failure_with_no_matching_request(): void
    {
        $request = new Request(new Psr7Request('GET', 'http://untracked.opentelemetry.io'));

        Event::dispatch(new ConnectionFailed($request, new ConnectionException('Failure')));

        self::assertCount(0, $this->storage);
    }
}
