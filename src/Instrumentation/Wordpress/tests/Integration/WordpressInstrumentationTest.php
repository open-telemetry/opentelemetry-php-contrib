<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\Wordpress\Integration;

use ArrayObject;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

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

    public function test_wp_main_is_an_internal_span_with_code_attributes(): void
    {
        (new \WP())->main();

        $span = $this->exportedSpan('WP.main');
        $method = new ReflectionMethod(\WP::class, 'main');

        $this->assertSame(SpanKind::KIND_INTERNAL, $span->getKind());
        $this->assertSame([
            'code.function.name' => 'WP::main',
            'code.file.path' => $method->getFileName(),
            'code.line.number' => $method->getStartLine(),
        ], $span->getAttributes()->toArray());
    }

    public function test_wp_request_steps_nest_under_wp_main(): void
    {
        (new \WP())->main();

        $main = $this->exportedSpan('WP.main');
        $steps = [
            'WP.init',
            'WP.parse_request',
            'WP.send_headers',
            'WP.query_posts',
            'WP.handle_404',
            'WP.register_globals',
        ];

        $this->assertSame(
            [...$steps, 'WP.main'],
            array_map(static fn (SpanDataInterface $span) => $span->getName(), $this->storage->getArrayCopy()),
        );
        foreach ($steps as $name) {
            $span = $this->exportedSpan($name);
            $this->assertSame(SpanKind::KIND_INTERNAL, $span->getKind(), $name);
            $this->assertSame($main->getSpanId(), $span->getParentSpanId(), $name);
        }
    }

    public function test_get_single_template_is_a_span(): void
    {
        \get_single_template();

        $span = $this->exportedSpan('get_single_template');

        $this->assertSame(SpanKind::KIND_INTERNAL, $span->getKind());
        $this->assertSame('get_single_template', $span->getAttributes()->get('code.function.name'));
    }

    public function test_exception_is_recorded_and_sets_error_status(): void
    {
        $wp = new class() extends \WP {
            public function init(): void
            {
                throw new RuntimeException('boom');
            }
        };

        try {
            $wp->main();
            $this->fail('The exception should propagate');
        } catch (RuntimeException) {
        }

        $init = $this->exportedSpan('WP.init');
        $this->assertSame(StatusCode::STATUS_ERROR, $init->getStatus()->getCode());
        $this->assertSame('boom', $init->getStatus()->getDescription());
        $this->assertCount(1, $init->getEvents());
        $this->assertSame('exception', $init->getEvents()[0]->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $this->exportedSpan('WP.main')->getStatus()->getCode());
    }

    public function test_wpdb_constructor_records_the_database_and_connects(): void
    {
        new \wpdb('user', 'secret', 'wordpress', 'localhost');

        $construct = $this->exportedSpan('wpdb.__construct');
        $connect = $this->exportedSpan('wpdb.db_connect');

        $this->assertSame('wordpress', $construct->getAttributes()->get('db.namespace'));
        $this->assertSame('mysql', $construct->getAttributes()->get('db.system.name'));
        $this->assertNotContains('secret', $construct->getAttributes()->toArray());
        $this->assertSame(SpanKind::KIND_CLIENT, $connect->getKind());
        $this->assertSame($construct->getSpanId(), $connect->getParentSpanId());
    }

    public function test_wpdb_query_is_a_client_span_with_the_query_text(): void
    {
        $wpdb = new \wpdb('user', 'secret', 'wordpress', 'localhost');
        $wpdb->query('SELECT 1');

        $span = $this->exportedSpan('wpdb.query');

        $this->assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        $this->assertSame('SELECT 1', $span->getAttributes()->get('db.query.text'));
    }

    public function test_wpdb_close_is_a_client_span(): void
    {
        $wpdb = new \wpdb('user', 'secret', 'wordpress', 'localhost');
        $wpdb->close();

        $this->assertSame(SpanKind::KIND_CLIENT, $this->exportedSpan('wpdb.close')->getKind());
    }

    private function exportedSpan(string $name): SpanDataInterface
    {
        foreach ($this->storage as $span) {
            if ($span->getName() === $name) {
                return $span;
            }
        }

        $this->fail(sprintf('No span named %s was exported', $name));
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
