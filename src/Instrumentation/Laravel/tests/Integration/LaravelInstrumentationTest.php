<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Integration;

use Exception;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Common\Time\TestClock;
use OpenTelemetry\SemConv\Attributes\ClientAttributes;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ExceptionAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

/** @psalm-suppress UnusedClass */
class LaravelInstrumentationTest extends TestCase
{
    #[\Override]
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
        $this->assertSame('GET', $span->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertFalse($span->getAttributes()->has(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL));

        $response = Http::fake()->get('https://opentelemetry.io');
        /** @psalm-suppress PossiblyUndefinedMethod */
        $this->assertEquals(200, $response->status());
        $span = $this->storage[1];
        $this->assertSame('GET', $span->getName());
    }

    public function test_body_sizes_and_client_port_are_integers(): void
    {
        $this->router()->post('/', fn () => response('Hello')->header('Content-Length', '5'));
        $this->call('POST', '/', server: ['CONTENT_LENGTH' => '3', 'REMOTE_PORT' => '51234']);
        Http::fake(['*' => Http::response('Hello', 200, ['Content-Length' => '5'])])->get('https://opentelemetry.io');

        $this->assertCount(2, $this->storage);
        $server = $this->storage[0]->getAttributes();
        $this->assertSame(3, $server->get(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE));
        $this->assertSame(5, $server->get(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE));
        $this->assertSame(51234, $server->get(ClientAttributes::CLIENT_PORT));
        $client = $this->storage[1]->getAttributes();
        $this->assertSame(5, $client->get(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE));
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
        $this->assertNull($span->getAttributes()->get(ServerAttributes::SERVER_ADDRESS));
        $this->assertNull($span->getAttributes()->get(ServerAttributes::SERVER_PORT));

        /** @var \OpenTelemetry\SDK\Logs\ReadWriteLogRecord $logRecord */
        $logRecord = $this->storage[0];
        $this->assertSame('Log info', $logRecord->getBody());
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

    public function test_invalid_method_override_is_still_rejected(): void
    {
        $this->router()->post('/', fn () => response('ok'));

        $response = $this->call('POST', '/', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => '__construct']);

        $this->assertSame($this->rejectedStatus(), $response->status());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame('HTTP', $span->getName());
        $this->assertSame('_OTHER', $span->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertSame('POST', $span->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL));
    }

    public function test_malformed_host_is_still_rejected(): void
    {
        // The route reads the host, as not every Laravel version does so for each request.
        $this->router()->get('/', fn (Request $request) => response($request->getHost()));

        // `Request::create()`'s URI parsing always overwrites HTTP_HOST, so the
        // header has to be forced onto the request after construction.
        $request = Request::create('/');
        $request->headers->set('HOST', 'evil host!.example.com');

        /** @psalm-suppress PossiblyNullReference */
        $response = $this->app->make(HttpKernel::class)->handle($request);

        $this->assertSame($this->rejectedStatus(), $response->getStatusCode());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertFalse($span->getAttributes()->has(ServerAttributes::SERVER_ADDRESS));
        $this->assertFalse($span->getAttributes()->has(UrlAttributes::URL_FULL));
    }

    public function test_host_rejected_before_the_kernel_is_not_reported(): void
    {
        $this->router()->get('/', fn () => response('ok'));

        $request = Request::create('/');
        $request->headers->set('HOST', 'evil host!.example.com');

        // The application reads the host first and ignores the failure, so later reads return an empty host.
        try {
            $request->getHost();
            $this->fail('The request accepted a malformed host.');
        } catch (SuspiciousOperationException) {
        }

        /** @psalm-suppress PossiblyNullReference */
        $this->app->make(HttpKernel::class)->handle($request);

        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertFalse($span->getAttributes()->has(ServerAttributes::SERVER_ADDRESS));
        $this->assertFalse($span->getAttributes()->has(UrlAttributes::URL_FULL));
    }

    public function test_untrusted_host_is_still_rejected(): void
    {
        $this->router()->get('/', fn (Request $request) => response($request->getHost()));
        // Trusted hosts are static, so on a long-lived worker they are already set when the hook runs.
        Request::setTrustedHosts(['^app\.example\.com$']);

        try {
            /** @psalm-suppress PossiblyNullReference */
            $response = $this->app->make(HttpKernel::class)->handle(Request::create('http://evil.example.com/'));
        } finally {
            Request::setTrustedHosts([]);
        }

        $this->assertSame($this->rejectedStatus(), $response->getStatusCode());
        $this->assertCount(1, $this->storage);
        $this->assertFalse($this->storage[0]->getAttributes()->has(ServerAttributes::SERVER_ADDRESS));
    }

    /**
     * Laravel 10 answers a request that fails Symfony's validation with 404, and later versions with 400.
     */
    private function rejectedStatus(): int
    {
        return version_compare(Application::VERSION, '11.0.0', '<') ? 404 : 400;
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

    /**
     * A timestamp that a float cannot hold: cast to one, it comes back 56ns later.
     */
    private const NOW = 1796000000000000200;

    /** @psalm-suppress PossiblyUnusedParam Psalm does not follow the data provider on Laravel 10. */
    #[DataProvider('eventTimes')]
    public function test_sql_span_does_not_start_after_it_ends(?float $time, int $expectedStart): void
    {
        Clock::setDefault(new TestClock(self::NOW));

        try {
            event(new QueryExecuted('select 1', [], $time, DB::connection()));
        } finally {
            Clock::reset();
        }

        $span = $this->storage[0];
        $this->assertSame('sql SELECT', $span->getName());
        $this->assertSame(self::NOW, $span->getEndEpochNanos());
        $this->assertSame($expectedStart, $span->getStartEpochNanos());
    }

    /** @psalm-suppress PossiblyUnusedParam Psalm does not follow the data provider on Laravel 10. */
    #[DataProvider('eventTimes')]
    public function test_redis_span_does_not_start_after_it_ends(?float $time, int $expectedStart): void
    {
        Clock::setDefault(new TestClock(self::NOW));

        try {
            event(new CommandExecuted('get', ['key'], $time, $this->createStub(RedisConnection::class)));
        } finally {
            Clock::reset();
        }

        $span = $this->storage[0];
        $this->assertSame('GET', $span->getName());
        $this->assertSame(self::NOW, $span->getEndEpochNanos());
        $this->assertSame($expectedStart, $span->getStartEpochNanos());
    }

    /**
     * @return iterable<string, array{?float, int}>
     * @psalm-suppress PossiblyUnusedMethod
     */
    public static function eventTimes(): iterable
    {
        yield 'no time, which Laravel documents as possible' => [null, self::NOW];
        yield 'a time Laravel rounded to zero' => [0.0, self::NOW];
        yield 'a time in milliseconds' => [1.5, self::NOW - 1_500_000];
    }

    private function router(): Router
    {
        /** @psalm-suppress PossiblyNullReference */
        return $this->app->make(Router::class);
    }
}
