<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Psr18\Integration;

use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

class Psr18InstrumentationTest extends TestCase
{
    use TestState;

    private ClientInterface&MockObject $client;

    public function setUp(): void
    {
        $this->client = $this->createMock(ClientInterface::class);
    }

    #[DataProvider('requestProvider')]
    public function test_send_request(string $method, string $uri, int $statusCode): void
    {
        $request = new Request(
            $method,
            $uri,
            [],
            'body',
            '1.1',
        );
        $response = new Response($statusCode);

        $this->assertCount(0, $this->spanStorage);
        $this->client
            ->expects($this->once())
            ->method('sendRequest')
            ->with($this->callback(function (RequestInterface $request) {
                $this->assertTrue($request->hasHeader('traceparent'), 'traceparent has been injected into request');
                $this->assertNotEmpty($request->getHeaderLine('traceparent'));

                return true;
            }))
            ->willReturn($response);
        $this->client->sendRequest($request);
        $this->assertCount(1, $this->spanStorage);

        /** @var ImmutableSpan $span */
        $span = $this->spanStorage[0];

        $this->assertStringContainsString($method, $span->getName());
        $this->assertTrue($span->getAttributes()->has(UrlAttributes::URL_FULL));
        $this->assertSame($uri, $span->getAttributes()->get(UrlAttributes::URL_FULL));
        $this->assertTrue($span->getAttributes()->has(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertSame($method, $span->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertTrue($span->getAttributes()->has(HttpAttributes::HTTP_RESPONSE_STATUS_CODE));
        $this->assertSame($statusCode, $span->getAttributes()->get(HttpAttributes::HTTP_RESPONSE_STATUS_CODE));
    }

    public function test_body_sizes_are_integers(): void
    {
        $this->client->method('sendRequest')->willReturn(new Response(200, ['Content-Length' => '5']));
        $this->client->sendRequest(new Request('POST', 'http://example.com/foo', ['Content-Length' => '4'], 'body'));

        $attributes = $this->spanStorage[0]->getAttributes();
        $this->assertSame(4, $attributes->get(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE));
        $this->assertSame(5, $attributes->get(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE));
    }

    public function test_body_sizes_are_left_out_without_content_length(): void
    {
        $this->client->method('sendRequest')->willReturn(new Response(200));
        $this->client->sendRequest(new Request('GET', 'http://example.com/foo'));

        $attributes = $this->spanStorage[0]->getAttributes();
        $this->assertFalse($attributes->has(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE));
        $this->assertFalse($attributes->has(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE));
    }

    public static function requestProvider(): array
    {
        return [
            'HTTP GET' => ['GET', 'http://example.com/foo', 200],
            'HTTPS POST' => ['POST', 'https://example.com/bar', 401],
        ];
    }

    #[DataProvider('requestHeadersEnvProvider')]
    public function test_capture_request_headers(string $envVar): void
    {
        putenv(sprintf('%s=x-custom-header,accept', $envVar));

        try {
            $request = new Request('GET', 'http://example.com/foo', ['x-custom-header' => 'my-value', 'accept' => 'application/json']);
            $this->client->method('sendRequest')->willReturn(new Response(200));
            $this->client->sendRequest($request);

            /** @var ImmutableSpan $span */
            $span = $this->spanStorage[0];
            $this->assertSame(['my-value'], $span->getAttributes()->get('http.request.header.x-custom-header'));
            $this->assertSame(['application/json'], $span->getAttributes()->get('http.request.header.accept'));
        } finally {
            putenv($envVar);
        }
    }

    public static function requestHeadersEnvProvider(): array
    {
        return [
            'standardized' => ['OTEL_INSTRUMENTATION_HTTP_CLIENT_CAPTURE_REQUEST_HEADERS'],
            'legacy' => ['OTEL_PHP_INSTRUMENTATION_HTTP_REQUEST_HEADERS'],
        ];
    }

    #[DataProvider('responseHeadersEnvProvider')]
    public function test_capture_response_headers(string $envVar): void
    {
        putenv(sprintf('%s=x-custom-header,content-type', $envVar));

        try {
            $request = new Request('GET', 'http://example.com/foo');
            $response = new Response(200, ['x-custom-header' => 'my-value', 'content-type' => 'application/json']);
            $this->client->method('sendRequest')->willReturn($response);
            $this->client->sendRequest($request);

            /** @var ImmutableSpan $span */
            $span = $this->spanStorage[0];
            $this->assertSame(['my-value'], $span->getAttributes()->get('http.response.header.x-custom-header'));
            $this->assertSame(['application/json'], $span->getAttributes()->get('http.response.header.content-type'));
        } finally {
            putenv($envVar);
        }
    }

    public static function responseHeadersEnvProvider(): array
    {
        return [
            'standardized' => ['OTEL_INSTRUMENTATION_HTTP_CLIENT_CAPTURE_RESPONSE_HEADERS'],
            'legacy' => ['OTEL_PHP_INSTRUMENTATION_HTTP_RESPONSE_HEADERS'],
        ];
    }
}
