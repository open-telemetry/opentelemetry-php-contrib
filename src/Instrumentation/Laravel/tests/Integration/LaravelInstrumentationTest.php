<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Integration;

use Exception;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Common\Time\TestClock;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ExceptionAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;

/** @psalm-suppress UnusedClass */
class LaravelInstrumentationTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        // Setup default database to use sqlite :memory:
        $app['config']->set('database.default', 'testbench');
        $app['config']->set('database.connections.testbench', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    public function test_request_response(): void
    {
        $this->router()->get('/', fn () => null);

        $this->assertCount(0, $this->storage);
        $response = $this->call('GET', '/');
        $this->assertEquals(200, $response->status());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame('GET /', $span->getName());
        $this->assertSame('https://opentelemetry.io/schemas/1.45.0', $span->getInstrumentationScope()->getSchemaUrl());
        $this->assertSame('GET', $span->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertFalse($span->getAttributes()->has('http.request.method_original'));
        $this->assertSame('1.1', $span->getAttributes()->get('network.protocol.version'));
        $this->assertFalse($span->getAttributes()->has('error.type'));

        $response = Http::fake()->get('https://opentelemetry.io');
        $this->assertEquals(200, $response->status());
        $span = $this->storage[1];
        $this->assertSame('GET', $span->getName());
        $this->assertSame('https://opentelemetry.io/schemas/1.45.0', $span->getInstrumentationScope()->getSchemaUrl());
    }

    public function test_server_error_sets_error_type(): void
    {
        $this->router()->get('/', fn () => response('broken', 503));

        $this->call('GET', '/');

        $span = $this->storage[0];
        $this->assertSame('503', $span->getAttributes()->get('error.type'));
    }

    public function test_unknown_method_is_reported_as_other(): void
    {
        $this->call('PURGE', '/');

        $span = $this->storage[0];
        $this->assertSame('HTTP', $span->getName());
        $this->assertSame('_OTHER', $span->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertSame('PURGE', $span->getAttributes()->get('http.request.method_original'));
    }

    public function test_cache_log_db(): void
    {
        $this->router()->get('/hello', function () {
            $text = 'Hello Cruel World';
            cache()->forever('opentelemetry', 'opentelemetry');
            Log::info('Log info', ['test' => true]);
            cache()->get('opentelemetry.io', 'php');
            cache()->get('opentelemetry', 'php');
            cache()->forget('opentelemetry');
            DB::select('select 1');

            return view('welcome', ['text' => $text]);
        });

        $this->assertCount(0, $this->storage);
        $response = $this->call('GET', '/hello');
        $this->assertEquals(200, $response->status());
        $this->assertCount(3, $this->storage);
        $span = $this->storage[2];
        $this->assertSame('GET /hello', $span->getName());
        $this->assertSame('http://localhost/hello', $span->getAttributes()->get(UrlAttributes::URL_FULL));
        $this->assertCount(4, $span->getEvents());
        $this->assertSame('cache set', $span->getEvents()[0]->getName());
        $this->assertSame('cache miss', $span->getEvents()[1]->getName());
        $this->assertSame('cache hit', $span->getEvents()[2]->getName());
        $this->assertSame('cache forget', $span->getEvents()[3]->getName());

        $span = $this->storage[1];
        $this->assertSame('sql SELECT', $span->getName());
        $this->assertSame('SELECT', $span->getAttributes()->get(DbAttributes::DB_OPERATION_NAME));
        $this->assertSame(':memory:', $span->getAttributes()->get(DbAttributes::DB_NAMESPACE));
        $this->assertSame('select 1', $span->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
        $this->assertSame('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertSame('https://opentelemetry.io/schemas/1.45.0', $span->getInstrumentationScope()->getSchemaUrl());
        $this->assertNull($span->getAttributes()->get(ServerAttributes::SERVER_ADDRESS));
        $this->assertNull($span->getAttributes()->get(ServerAttributes::SERVER_PORT));

        /** @var \OpenTelemetry\SDK\Logs\ReadWriteLogRecord $logRecord */
        $logRecord = $this->storage[0];
        $this->assertSame('Log info', $logRecord->getBody());
        $this->assertSame('https://opentelemetry.io/schemas/1.45.0', $logRecord->getInstrumentationScope()->getSchemaUrl());
        $this->assertSame('info', $logRecord->getSeverityText());
        $this->assertSame(9, $logRecord->getSeverityNumber());
        $this->assertArrayHasKey('context', $logRecord->getAttributes()->toArray());
        $this->assertSame(['test' => true], $logRecord->getAttributes()->get('context'));
    }

    public function test_low_cardinality_route_span_name(): void
    {
        $this->router()->get('/hello/{name}', fn () => null)->name('hello-name');

        $this->assertCount(0, $this->storage);
        $response = $this->call('GET', '/hello/opentelemetry');
        $this->assertEquals(200, $response->status());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame('GET /hello/{name}', $span->getName());
    }

    public function test_route_span_name_if_not_found(): void
    {
        $this->assertCount(0, $this->storage);
        $response = $this->call('GET', '/not-found');
        $this->assertEquals(404, $response->status());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame('GET', $span->getName());
    }

    public function test_records_exception_in_logs(): void
    {
        $this->router()->get('/exception', fn () => throw new Exception('Test exception'));
        $this->call('GET', '/exception');
        $logRecord = $this->storage[0];
        $this->assertEquals(Exception::class, $logRecord->getAttributes()->get(ExceptionAttributes::EXCEPTION_TYPE));
        $this->assertEquals('Test exception', $logRecord->getAttributes()->get(ExceptionAttributes::EXCEPTION_MESSAGE));
        $this->assertNotNull($logRecord->getAttributes()->get(ExceptionAttributes::EXCEPTION_STACKTRACE));
    }

    public function test_url_path_root(): void
    {
        $this->router()->get('/', fn () => null);
        $this->call('GET', '/');
        $span = $this->storage[0];
        $this->assertSame('/', $span->getAttributes()->get(UrlAttributes::URL_PATH));
    }

    public function test_url_path_non_root(): void
    {
        $this->router()->get('/hello', fn () => null);
        $this->call('GET', '/hello');
        $span = $this->storage[0];
        $this->assertSame('/hello', $span->getAttributes()->get(UrlAttributes::URL_PATH));
    }

    public function test_url_path_root_with_query_string(): void
    {
        $this->router()->get('/', fn () => null);
        $this->call('GET', '/?foo=bar');
        $span = $this->storage[0];
        $this->assertSame('/', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        $this->assertSame('foo=bar', $span->getAttributes()->get(UrlAttributes::URL_QUERY));
    }

    public function test_url_path_with_query_string(): void
    {
        $this->router()->get('/hello', fn () => null);
        $this->call('GET', '/hello?foo=bar');
        $span = $this->storage[0];
        $this->assertSame('/hello', $span->getAttributes()->get(UrlAttributes::URL_PATH));
        $this->assertSame('foo=bar', $span->getAttributes()->get(UrlAttributes::URL_QUERY));
    }

    public function test_url_query_absent_without_query_string(): void
    {
        $this->router()->get('/hello', fn () => null);
        $this->call('GET', '/hello');
        $span = $this->storage[0];
        $this->assertFalse($span->getAttributes()->has(UrlAttributes::URL_QUERY));
    }

    public function test_malformed_method_override_header_does_not_break_instrumentation(): void
    {
        $this->router()->post('/', fn () => response('ok'));

        // Triggers Symfony's SuspiciousOperationException in getMethod(); see Kernel::httpMethod().
        $response = $this->call('POST', '/', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => '__construct']);

        $this->assertSame(200, $response->status());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame('POST /', $span->getName());
    }

    public function test_malformed_host_header_does_not_break_instrumentation(): void
    {
        $this->router()->get('/', fn () => response('ok'));

        // `Request::create()`'s URI parsing always overwrites HTTP_HOST, so the
        // header has to be forced onto the request after construction.
        $request = Request::create('/');
        $request->headers->set('HOST', 'evil host!.example.com');

        $response = $this->app->make(HttpKernel::class)->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame('', $span->getAttributes()->get(ServerAttributes::SERVER_ADDRESS));
    }

    public function test_unknown_sql_operation_span_name(): void
    {
        $this->router()->get('/pragma', function () {
            DB::statement('PRAGMA table_info(sqlite_master)');

            return response('ok');
        });

        $this->call('GET', '/pragma');

        $span = $this->storage[0];
        $this->assertSame('sql', $span->getName());
        $this->assertNull($span->getAttributes()->get(DbAttributes::DB_OPERATION_NAME));
    }

    public function test_sql_span_uses_api_clock(): void
    {
        $now = TestClock::DEFAULT_START_EPOCH;
        Clock::setDefault(new TestClock($now));

        try {
            $this->router()->get('/clock', function () {
                DB::select('select 1');

                return response('ok');
            });

            $this->call('GET', '/clock');
        } finally {
            Clock::reset();
        }

        $span = $this->storage[0];
        $this->assertSame('sql SELECT', $span->getName());
        $this->assertSame($now, $span->getEndEpochNanos());
        $this->assertLessThanOrEqual($now, $span->getStartEpochNanos());
    }

    private function router(): Router
    {
        /** @psalm-suppress PossiblyNullReference */
        return $this->app->make(Router::class);
    }
}
