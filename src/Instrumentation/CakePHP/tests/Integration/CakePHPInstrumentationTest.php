<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\CakePHP\Integration;

use Cake\Core\HttpApplicationInterface;
use Cake\Http\Server;
use Cake\Http\ServerRequest;
use Cake\TestSuite\IntegrationTestTrait;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SemConv\Attributes\ClientAttributes;

/**
 * @covers \OpenTelemetry\Contrib\Instrumentation\CakePHP\CakePHPInstrumentation
 */
class CakePHPInstrumentationTest extends TestCase
{
    use IntegrationTestTrait;

    private const TRACE_ID = 'ff000000000000000000000000000041';
    private const SPAN_ID = 'ff00000000000041';
    private const TRACEPARENT_HEADER = '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01';

    public function setUp(): void
    {
        parent::setUp();
        $this->configRequest(['headers'=>['Accept'=>'application/json']]);
    }

    public function test_index(): void
    {
        $this->assertCount(0, $this->storage);

        $this->configRequest(['headers'=>[
            'Accept'=>'application/json',
            'traceparent' => '01-' . self::TRACE_ID . '-' . self::SPAN_ID . '-ff',
        ]]);

        $this->get('/article');

        $this->assertCount(2, $this->storage);
        /** @var ImmutableSpan $span */
        $serverSpan = $this->storage[1];
        $this->assertSame(StatusCode::STATUS_UNSET, $serverSpan->getStatus()->getCode());
        $this->assertSame('GET', $serverSpan->getName());
        $this->assertSame(SpanKind::KIND_SERVER, $serverSpan->getKind());
        $this->assertGreaterThan(0, $serverSpan->getAttributes()->count());
        $attributes = $serverSpan->getAttributes()->toArray();
        $this->assertSame('Cake\Http\Server::run', $attributes['code.function.name']);
        $this->assertSame('GET', $attributes['http.request.method']);
        $this->assertSame(200, $attributes['http.response.status_code']);
        $this->assertSame(self::TRACE_ID, $serverSpan->getParentContext()->getTraceId());
        $this->assertSame(self::SPAN_ID, $serverSpan->getParentContext()->getSpanId());

        /** @var ImmutableSpan $span */
        $controllerSpan = $this->storage[0];
        $this->assertSame(StatusCode::STATUS_UNSET, $controllerSpan->getStatus()->getCode());
        $this->assertSame('Cake\Controller\Controller::invokeAction', $controllerSpan->getName());
        $this->assertSame(SpanKind::KIND_INTERNAL, $controllerSpan->getKind());
        $this->assertGreaterThan(0, $controllerSpan->getAttributes()->count());
        $attributes = $controllerSpan->getAttributes()->toArray();
        $this->assertSame('Cake\Controller\Controller::invokeAction', $attributes['code.function.name']);
        $this->assertSame($serverSpan->getTraceId(), $controllerSpan->getParentContext()->getTraceId());
        $this->assertSame($serverSpan->getSpanId(), $controllerSpan->getParentContext()->getSpanId());
    }

    public function test_exception(): void
    {
        $this->assertCount(0, $this->storage);

        $this->get('/article/exception');

        $this->assertCount(2, $this->storage);
        /** @var ImmutableSpan $span */
        $span = $this->storage[0];
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $event = $span->getEvents()[0];
        $this->assertSame('exception', $event->getName());
        $this->assertSame('kaboom', $event->getAttributes()->get('exception.message'));

        /** @var ImmutableSpan $span */
        $serverSpan = $this->storage[1];
        $this->assertSame(StatusCode::STATUS_ERROR, $serverSpan->getStatus()->getCode());
        $event = $serverSpan->getEvents()[0];
        $this->assertSame('exception', $event->getName());
        $this->assertSame('kaboom', $event->getAttributes()->get('exception.message'));
    }

    public function test_low_cardinality_route_attribute(): void
    {
        $this->get('/article/1234');

        /** @var ImmutableSpan $span */
        $span = $this->storage[1];
        $attributes = $span->getAttributes()->toArray();
        $this->assertSame('/article/{id}', $attributes['http.route']);
    }

    public function test_fallback_route(): void
    {
        $this->get('/article/update');

        /** @var ImmutableSpan $span */
        $span = $this->storage[1];
        $attributes = $span->getAttributes()->toArray();
        $this->assertSame('/{controller}/{action}/*', $attributes['http.route']);
    }

    public function test_client_address(): void
    {
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '203.0.113.7']]);
        $this->get('/article');

        $this->assertCount(2, $this->storage);
        $this->assertSame('203.0.113.7', $this->storage[1]->getAttributes()->get(ClientAttributes::CLIENT_ADDRESS));
    }

    public function test_client_address_behind_a_trusted_proxy(): void
    {
        $request = new ServerRequest([
            'url' => '/article',
            'environment' => ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'],
        ]);
        $request->trustProxy = true;

        $app = $this->createApp();
        $this->assertInstanceOf(HttpApplicationInterface::class, $app);
        (new Server($app))->run($request);

        $this->assertCount(2, $this->storage);
        $this->assertSame('203.0.113.7', $this->storage[1]->getAttributes()->get(ClientAttributes::CLIENT_ADDRESS));
    }

    public function test_response_code_4xx_does_not_set_error_status(): void
    {
        $this->assertCount(0, $this->storage);

        $this->get('/article/clientErrorResponse');

        $this->assertCount(2, $this->storage);
        /** @var ImmutableSpan $controllerSpan */
        $controllerSpan = $this->storage[0];
        $this->assertSame(StatusCode::STATUS_UNSET, $controllerSpan->getStatus()->getCode());
        $this->assertCount(0, $controllerSpan->getEvents());
        $this->assertSame(400, $controllerSpan->getAttributes()->toArray()['http.response.status_code']);

        /** @var ImmutableSpan $serverSpan */
        $serverSpan = $this->storage[1];
        $this->assertSame(StatusCode::STATUS_UNSET, $serverSpan->getStatus()->getCode());
        $this->assertCount(0, $serverSpan->getEvents());
        $this->assertSame(400, $serverSpan->getAttributes()->toArray()['http.response.status_code']);
    }

    public function test_response_code_5xx_sets_error_status(): void
    {
        $this->assertCount(0, $this->storage);

        $this->get('/article/serverErrorResponse');

        $this->assertCount(2, $this->storage);
        /** @var ImmutableSpan $controllerSpan */
        $controllerSpan = $this->storage[0];
        $this->assertSame(StatusCode::STATUS_ERROR, $controllerSpan->getStatus()->getCode());
        $this->assertSame(500, $controllerSpan->getAttributes()->toArray()['http.response.status_code']);

        /** @var ImmutableSpan $serverSpan */
        $serverSpan = $this->storage[1];
        $this->assertSame(StatusCode::STATUS_ERROR, $serverSpan->getStatus()->getCode());
        $this->assertSame(500, $serverSpan->getAttributes()->toArray()['http.response.status_code']);
    }
}
