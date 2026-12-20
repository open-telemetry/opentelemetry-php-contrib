<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\Wordpress\Integration;

use ArrayObject;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/wordpress.php';

class WordpressInstrumentationTest extends TestCase
{
    private ScopeInterface $scope;
    private ArrayObject $storage;
    private array $server;

    public function setUp(): void
    {
        $this->server = $_SERVER;
        $this->storage = new ArrayObject();
        $tracerProvider = new TracerProvider(
            new SimpleSpanProcessor(
                new InMemoryExporter($this->storage)
            )
        );

        $this->scope = Configurator::create()
            ->withTracerProvider($tracerProvider)
            ->withPropagator(TraceContextPropagator::getInstance())
            ->activate();
    }

    public function tearDown(): void
    {
        $_SERVER = $this->server;
        $this->scope->detach();
    }

    public function test_root_span_describes_the_request(): void
    {
        $_SERVER = array_merge($_SERVER, [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/blog/hello?p=1',
            'QUERY_STRING' => 'p=1',
            'SCRIPT_NAME' => '/index.php',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTPS' => 'on',
            'HTTP_HOST' => 'example.com:8443',
            'HTTP_USER_AGENT' => 'test-agent',
            'CONTENT_LENGTH' => '42',
        ]);

        $span = $this->startRootSpan();

        $this->assertSame('POST /index.php', $span->getName());
        $this->assertSame(SpanKind::KIND_SERVER, $span->getKind());
        $this->assertSame([
            'url.full' => 'https://example.com:8443/blog/hello?p=1',
            'url.scheme' => 'https',
            'url.path' => '/blog/hello',
            'http.request.method' => 'POST',
            'network.protocol.version' => '1.1',
            'user_agent.original' => 'test-agent',
            'http.request.body.size' => 42,
            'server.address' => 'example.com',
            'server.port' => 8443,
        ], $span->getAttributes()->toArray());
    }

    public function test_root_span_continues_the_incoming_trace(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

        $span = $this->startRootSpan();

        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $span->getTraceId());
        $this->assertSame('b7ad6b7169203331', $span->getParentSpanId());
    }

    public function test_root_span_omits_body_size_without_content_length(): void
    {
        unset($_SERVER['CONTENT_LENGTH']);

        $span = $this->startRootSpan();

        $this->assertArrayNotHasKey('http.request.body.size', $span->getAttributes()->toArray());
    }

    /**
     * The root span stays open until shutdown, so read it while it is active,
     * then end it and detach its scope.
     */
    private function startRootSpan(): SpanDataInterface
    {
        \wp_initial_constants();

        $span = Span::getCurrent();
        $this->assertInstanceOf(ReadableSpanInterface::class, $span);
        $data = $span->toSpanData();

        $span->end();
        Context::storage()->scope()?->detach();

        return $data;
    }
}
