<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\Wordpress\Integration;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

require_once __DIR__ . '/Fixtures/wordpress.php';

class WordpressInstrumentationTest extends TestCase
{
    use TestState;

    private array $server;

    public function setUp(): void
    {
        $this->server = $_SERVER;
    }

    public function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    public function test_root_span_describes_the_request(): void
    {
        $_SERVER = array_merge($_SERVER, [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/blog/hello?p=1',
            'QUERY_STRING' => 'p=1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTPS' => 'on',
            'HTTP_HOST' => 'example.com:8443',
            'HTTP_USER_AGENT' => 'test-agent',
            'CONTENT_LENGTH' => '42',
        ]);

        $span = $this->startRootSpan();

        $this->assertSame('POST', $span->getName());
        $this->assertSame(SpanKind::KIND_SERVER, $span->getKind());
        $this->assertSame([
            'url.scheme' => 'https',
            'url.path' => '/blog/hello',
            'url.query' => 'p=1',
            'http.request.method' => 'POST',
            'network.protocol.version' => '1.1',
            'user_agent.original' => 'test-agent',
            'server.address' => 'example.com',
            'server.port' => 8443,
        ], $span->getAttributes()->toArray());
    }

    /**
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/registry/attributes/http.md#http-request-method
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/http/http-spans.md#name
     */
    public function test_root_span_reports_an_unknown_method_as_other(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'FOOBAR';

        $span = $this->startRootSpan();

        $this->assertSame('HTTP', $span->getName());
        $this->assertSame('_OTHER', $span->getAttributes()->get('http.request.method'));
        $this->assertSame('FOOBAR', $span->getAttributes()->get('http.request.method_original'));
    }

    public function test_root_span_omits_the_original_method_when_it_is_known(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $span = $this->startRootSpan();

        $this->assertSame('GET', $span->getAttributes()->get('http.request.method'));
        $this->assertArrayNotHasKey('http.request.method_original', $span->getAttributes()->toArray());
    }

    /**
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/registry/attributes/url.md#url-query
     */
    public function test_root_span_redacts_sensitive_query_values(): void
    {
        $_SERVER['QUERY_STRING'] = 'p=1&sig=secret';

        $span = $this->startRootSpan();

        $this->assertSame('p=1&sig=REDACTED', $span->getAttributes()->get('url.query'));
    }

    public function test_root_span_omits_url_query_without_one(): void
    {
        unset($_SERVER['QUERY_STRING']);

        $span = $this->startRootSpan();

        $this->assertArrayNotHasKey('url.query', $span->getAttributes()->toArray());
    }

    /**
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/http/http-spans.md#setting-serveraddress-and-serverport-attributes
     */
    #[DataProvider('defaultPorts')]
    public function test_root_span_uses_the_scheme_default_port(?string $https, int $port): void
    {
        $_SERVER['HTTP_HOST'] = 'example.com';
        $_SERVER['HTTPS'] = $https;

        $span = $this->startRootSpan();

        $this->assertSame('example.com', $span->getAttributes()->get('server.address'));
        $this->assertSame($port, $span->getAttributes()->get('server.port'));
    }

    public static function defaultPorts(): iterable
    {
        yield 'http' => [null, 80];
        yield 'https' => ['on', 443];
    }

    public function test_root_span_omits_server_address_without_host(): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['SERVER_NAME'], $_SERVER['SERVER_ADDR']);

        $span = $this->startRootSpan();

        $this->assertArrayNotHasKey('server.address', $span->getAttributes()->toArray());
        $this->assertArrayNotHasKey('server.port', $span->getAttributes()->toArray());
    }

    public function test_root_span_omits_user_agent_without_header(): void
    {
        unset($_SERVER['HTTP_USER_AGENT']);

        $span = $this->startRootSpan();

        $this->assertArrayNotHasKey('user_agent.original', $span->getAttributes()->toArray());
    }

    public function test_root_span_continues_the_incoming_trace(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

        $span = $this->startRootSpan();

        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $span->getTraceId());
        $this->assertSame('b7ad6b7169203331', $span->getParentSpanId());
    }

    /**
     * `http.request.body.size` is Opt-In on server spans.
     *
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/http/http-spans.md#http-server-span
     */
    public function test_root_span_omits_body_size_by_default(): void
    {
        $_SERVER['CONTENT_LENGTH'] = '42';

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
            array_map(static fn (SpanDataInterface $span) => $span->getName(), $this->spanStorage->getArrayCopy()),
        );
        foreach ($steps as $name) {
            $span = $this->exportedSpan($name);
            $this->assertSame(SpanKind::KIND_INTERNAL, $span->getKind(), $name);
            $this->assertSame($main->getSpanId(), $span->getParentSpanId(), $name);
        }
    }

    public function test_get_single_template_is_a_span(): void
    {
        $this->assertSame('single.php', \get_single_template());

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

    /**
     * `wpdb::prepare()` puts the values into the query text, so it isn't collected by default.
     *
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/database/database-spans.md#sanitization-of-dbquerytext
     */
    public function test_wpdb_query_is_a_client_span_without_the_query_text_by_default(): void
    {
        $wpdb = new \wpdb('user', 'secret', 'wordpress', 'localhost');
        $wpdb->query("SELECT * FROM wp_users WHERE user_login = 'admin'");

        $span = $this->exportedSpan('wpdb.query');

        $this->assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        $this->assertArrayNotHasKey('db.query.text', $span->getAttributes()->toArray());
    }

    public function test_wpdb_close_is_a_client_span(): void
    {
        $wpdb = new \wpdb('user', 'secret', 'wordpress', 'localhost');
        $wpdb->close();

        $this->assertSame(SpanKind::KIND_CLIENT, $this->exportedSpan('wpdb.close')->getKind());
    }

    /**
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/database/mysql.md#spans
     */
    public function test_wpdb_client_spans_set_the_database_system(): void
    {
        $wpdb = new \wpdb('user', 'secret', 'wordpress', 'localhost');
        $wpdb->query('SELECT 1');
        $wpdb->close();

        foreach (['wpdb.db_connect', 'wpdb.query', 'wpdb.close'] as $name) {
            $this->assertSame('mysql', $this->exportedSpan($name)->getAttributes()->get('db.system.name'), $name);
        }
    }

    /**
     * Without the extension the SDK falls back to a hook manager that does nothing, so a
     * missing extension would otherwise go unnoticed. The warning goes to the SDK's internal
     * log, not to the application's error handler, which may turn a PHP warning into an
     * exception or print it into the page. `php -n` loads no php.ini, so no extension other
     * than the built-in ones.
     */
    public function test_logs_a_warning_when_the_extension_is_not_loaded(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', "require {$autoload};"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
                'OTEL_TRACES_EXPORTER' => 'none',
                'OTEL_METRICS_EXPORTER' => 'none',
                'OTEL_LOGS_EXPORTER' => 'none',
            ],
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertStringContainsString('[warning] The opentelemetry extension must be loaded', $output);
        $this->assertStringNotContainsString('Warning:', $output);
    }

    private function exportedSpan(string $name): SpanDataInterface
    {
        foreach ($this->spanStorage as $span) {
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
