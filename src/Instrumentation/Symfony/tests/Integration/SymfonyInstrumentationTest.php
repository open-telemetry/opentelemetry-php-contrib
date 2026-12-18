<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\Symfony\tests\Integration;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Contrib\Propagation\TraceResponse\TraceResponsePropagator;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

class SymfonyInstrumentationTest extends AbstractTest
{
    public function tearDown(): void
    {
        Request::setTrustedHosts([]);
        Request::setTrustedProxies([], 0);

        parent::tearDown();
    }

    public function test_untrusted_host_is_still_rejected(): void
    {
        Request::setTrustedHosts(['^app\.example\.com$']);
        $kernel = $this->getHttpKernel($this->dispatcherReading(static fn (Request $request) => $request->getHost()));

        try {
            $kernel->handle(Request::create('http://evil.example.com/path'));
            $this->fail('The kernel accepted an untrusted host.');
        } catch (BadRequestHttpException $e) {
            $this->assertStringContainsString('Untrusted Host "evil.example.com"', $e->getMessage());
        }

        $this->assertCount(1, $this->storage);
        $attributes = $this->storage[0]->getAttributes();
        $this->assertFalse($attributes->has(ServerAttributes::SERVER_ADDRESS));
        $this->assertFalse($attributes->has(UrlAttributes::URL_FULL));
        $this->assertSame('/path', $attributes->get(UrlAttributes::URL_PATH));
    }

    public function test_host_rejected_before_the_kernel_is_not_reported(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());
        $request = Request::create('/path');
        $request->headers->set('HOST', 'evil host!.example.com');

        // The application reads the host first and ignores the failure, so later reads return an empty host.
        try {
            $request->getHost();
            $this->fail('The request accepted a malformed host.');
        } catch (SuspiciousOperationException) {
        }

        $kernel->terminate($request, $kernel->handle($request));

        $this->assertCount(1, $this->storage);
        $attributes = $this->storage[0]->getAttributes();
        $this->assertFalse($attributes->has(ServerAttributes::SERVER_ADDRESS));
        $this->assertFalse($attributes->has(UrlAttributes::URL_FULL));
        $this->assertSame('/path', $attributes->get(UrlAttributes::URL_PATH));
    }

    public function test_trusted_host_is_reported(): void
    {
        Request::setTrustedHosts(['^app\.example\.com$']);
        $kernel = $this->getHttpKernel($this->dispatcherReading(static fn (Request $request) => $request->getHost()));

        $request = Request::create('http://app.example.com/path');
        $kernel->terminate($request, $kernel->handle($request));

        $attributes = $this->storage[0]->getAttributes();
        $this->assertSame('app.example.com', $attributes->get(ServerAttributes::SERVER_ADDRESS));
        $this->assertSame('http://app.example.com/path', $attributes->get(UrlAttributes::URL_FULL));
        $this->assertSame('GET', $attributes->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertFalse($attributes->has(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL));
    }

    public function test_invalid_method_override_is_still_rejected(): void
    {
        $kernel = $this->getHttpKernel($this->dispatcherReading(static fn (Request $request) => $request->getMethod()));
        $request = Request::create('/', 'POST');
        $request->headers->set('X-HTTP-Method-Override', 'P@TCH');

        try {
            $kernel->handle($request);
            $this->fail('The kernel accepted an invalid method override.');
        } catch (BadRequestHttpException $e) {
            $this->assertStringContainsString('Invalid HTTP method override', $e->getMessage());
        }

        $this->assertCount(1, $this->storage);
        $this->assertSame('HTTP', $this->storage[0]->getName());
        $this->assertSame('_OTHER', $this->storage[0]->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertSame('POST', $this->storage[0]->getAttributes()->get(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL));
    }

    public function test_conflicting_forwarded_headers_are_still_rejected(): void
    {
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_HOST);
        $kernel = $this->getHttpKernel($this->dispatcherReading(static fn (Request $request) => $request->getHost()));
        $request = Request::create('/');
        $request->headers->set('Forwarded', 'host=one.example.com');
        $request->headers->set('X-Forwarded-Host', 'two.example.com');

        try {
            $kernel->handle($request);
            $this->fail('The kernel accepted conflicting forwarded headers.');
        } catch (BadRequestHttpException $e) {
            $this->assertStringContainsString('conflicting with each other', $e->getMessage());
        }
    }

    public function test_http_kernel_handle_exception(): void
    {
        $this->expectException(\RuntimeException::class);
        $kernel = $this->getHttpKernel(new EventDispatcher(), function () {
            throw new \RuntimeException();
        });
        $this->assertCount(0, $this->storage);

        $response = $kernel->handle(new Request());
        $kernel->terminate(new Request(), $response);

        $this->assertArrayHasKey(
            TraceResponsePropagator::TRACERESPONSE,
            $response->headers->all(),
            'traceresponse header is present if TraceResponsePropagator is present'
        );
    }

    public function test_http_kernel_marks_root_as_erroneous(): void
    {
        $this->expectException(HttpException::class);
        $kernel = $this->getHttpKernel(new EventDispatcher(), function () {
            throw new HttpException(500, 'foo');
        });
        $this->assertCount(0, $this->storage);

        $response = $kernel->handle(new Request(), HttpKernelInterface::MAIN_REQUEST, true);
        $kernel->terminate(new Request(), $response);

        $this->assertCount(1, $this->storage);
        $this->assertSame(500, $this->storage[0]->getAttributes()->get(HttpAttributes::HTTP_RESPONSE_STATUS_CODE));

        $this->assertSame(StatusCode::STATUS_ERROR, $this->storage[0]->getStatus()->getCode());
    }

    public function test_http_kernel_handle_attributes(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());
        $this->assertCount(0, $this->storage);
        $request = new Request();
        $request->attributes->set('_route', 'test_route');

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $attributes = $this->storage[0]->getAttributes();
        $this->assertCount(1, $this->storage);
        $this->assertEquals('GET test_route', $this->storage[0]->getName());
        // The request has no host, so there is no server address or full URL to report.
        $this->assertFalse($attributes->has(ServerAttributes::SERVER_ADDRESS));
        $this->assertFalse($attributes->has(UrlAttributes::URL_FULL));
        $this->assertEquals('GET', $attributes->get(HttpAttributes::HTTP_REQUEST_METHOD));
        $this->assertEquals('http', $attributes->get(UrlAttributes::URL_SCHEME));
        $this->assertEquals('test_route', $attributes->get(HttpAttributes::HTTP_ROUTE));
        $this->assertEquals(200, $attributes->get(HttpAttributes::HTTP_RESPONSE_STATUS_CODE));
        $this->assertEquals('1.0', $attributes->get(NetworkAttributes::NETWORK_PROTOCOL_VERSION));
        $this->assertEquals(5, $attributes->get(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE));

    }

    public function test_http_kernel_handle_stream_response(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher(), fn () => new StreamedResponse(function () {
            echo 'Hello';
            flush();
        }));
        $this->assertCount(0, $this->storage);

        $response = $kernel->handle(new Request());
        $kernel->terminate(new Request(), $response);

        $this->assertCount(1, $this->storage);
        $this->assertNull($this->storage[0]->getAttributes()->get(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE));
    }

    public function test_http_kernel_handle_binary_file_response(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher(), fn () => new BinaryFileResponse(__FILE__));
        $this->assertCount(0, $this->storage);

        $response = $kernel->handle(new Request());
        $kernel->terminate(new Request(), $response);

        $this->assertCount(1, $this->storage);
        $this->assertNull($this->storage[0]->getAttributes()->get(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE));

    }

    public function test_http_kernel_handle_with_empty_route(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());
        $this->assertCount(0, $this->storage);
        $request = new Request();
        $request->attributes->set('_route', '');

        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
        $kernel->terminate(new Request(), $response);

        $this->assertCount(1, $this->storage);
        $this->assertFalse($this->storage[0]->getAttributes()->has(HttpAttributes::HTTP_ROUTE));

    }

    public function test_http_kernel_handle_without_route(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());
        $this->assertCount(0, $this->storage);

        $response = $kernel->handle(new Request(), HttpKernelInterface::MAIN_REQUEST, true);
        $kernel->terminate(new Request(), $response);

        $this->assertCount(1, $this->storage);
        $this->assertFalse($this->storage[0]->getAttributes()->has(HttpAttributes::HTTP_ROUTE));

    }

    public function test_http_kernel_handle_subrequest(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());
        $this->assertCount(0, $this->storage);
        $request = new Request();
        $request->attributes->set('_controller', 'ErrorController');

        $response = $kernel->handle($request, HttpKernelInterface::SUB_REQUEST);
        $kernel->terminate($request, $response);

        $this->assertCount(1, $this->storage);

        $span = $this->storage[0];
        $this->assertSame('GET ErrorController', $span->getName());
        $this->assertSame(SpanKind::KIND_INTERNAL, $span->getKind());
    }

    public function test_http_kernel_handle_subrequest_with_various_controller_types(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());

        // String controller
        $request = new Request();
        $request->attributes->set('_controller', 'SomeController::index');
        $response = $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::SUB_REQUEST);
        $kernel->terminate($request, $response);
        $this->assertSame('GET SomeController::index', $this->storage[0]->getName());
        $this->storage->exchangeArray([]);

        // Array: [object, method]
        $controllerObj = new class() {};
        $request = new Request();
        $request->attributes->set('_controller', [$controllerObj, 'fooAction']);
        $response = $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::SUB_REQUEST);
        $kernel->terminate($request, $response);
        $this->assertSame('GET ' . get_class($controllerObj) . '::fooAction', $this->storage[0]->getName());
        $this->storage->exchangeArray([]);

        // Array: [class, method]
        $request = new Request();
        $request->attributes->set('_controller', ['SomeClass', 'barAction']);
        $response = $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::SUB_REQUEST);
        $kernel->terminate($request, $response);
        $this->assertSame('GET SomeClass::barAction', $this->storage[0]->getName());
        $this->storage->exchangeArray([]);
    }

    /**
     * @psalm-suppress UnevaluatedCode
     */
    public function test_http_kernel_handle_subrequest_with_null_and_object_controller(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());

        // Object controller  (should fallback to 'sub-request')
        $controllerObj2 = new class() {};
        $request = new Request();
        $request->attributes->set('_controller', $controllerObj2);
        $response = $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::SUB_REQUEST);
        $kernel->terminate($request, $response);
        $this->assertSame('GET sub-request', $this->storage[0]->getName());

        // Null/other controller (should fallback to 'sub-request')
        $request = new Request();
        $request->attributes->set('_controller', null);
        $response = $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::SUB_REQUEST);
        $kernel->terminate($request, $response);
        $this->assertSame('GET sub-request', $this->storage[0]->getName());
    }

    public function test_http_kernel_handle_subrequest_exception_is_recorded_and_span_ended(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher(), function () {
            throw new \RuntimeException('sub-request failed');
        });
        $request = new Request();
        $request->attributes->set('_controller', 'FailingController');

        try {
            // catch=false: exception propagates directly, matching HttpKernel::handleRaw failures
            $kernel->handle($request, HttpKernelInterface::SUB_REQUEST, false);
            $this->fail('Expected RuntimeException to be thrown');
        } catch (\RuntimeException) {
            // expected
        }

        // The sub-request span is ended by the handle() hook itself,
        // without waiting for terminate() (which only handles the main request)
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame('GET FailingController', $span->getName());
        $this->assertSame(SpanKind::KIND_INTERNAL, $span->getKind());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('sub-request failed', $span->getStatus()->getDescription());

        $events = $span->getEvents();
        $this->assertCount(1, $events);
        $this->assertSame('exception', $events[0]->getName());
    }

    public function test_http_kernel_handle_uncaught_exception_ends_span(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher(), function () {
            throw new \RuntimeException('something went wrong');
        });

        try {
            $kernel->handle(new Request());
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('something went wrong', $span->getStatus()->getDescription());
    }

    public function test_http_kernel_handle_5xx_response_is_error(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher(), fn () => new Response('Internal Server Error', 500));

        $response = $kernel->handle(new Request());
        $kernel->terminate(new Request(), $response);

        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame(500, $span->getAttributes()->get(HttpAttributes::HTTP_RESPONSE_STATUS_CODE));
    }

    public function test_unsampled_request_does_not_leave_its_context_for_the_next_request(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());

        $unsampled = new Request();
        $unsampled->headers->set('traceparent', '00-00000000000000000000000000000001-0000000000000001-00');
        $kernel->terminate($unsampled, $kernel->handle($unsampled));

        $this->assertFalse(Span::getCurrent()->getContext()->isValid());

        $request = new Request();
        $kernel->terminate($request, $kernel->handle($request));

        $this->assertFalse(Span::getCurrent()->getContext()->isValid());
        $this->assertCount(1, $this->storage);
        $span = $this->storage[0];
        $this->assertFalse($span->getParentContext()->isValid());
        $this->assertNotSame('00000000000000000000000000000001', $span->getTraceId());
    }

    public function test_traceresponse_is_on_the_response_before_terminate(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());
        $request = new Request();

        $response = $kernel->handle($request);

        $this->assertCount(0, $this->storage);
        $context = $request->attributes->get(SpanInterface::class)->getContext();
        $this->assertSame(
            sprintf('00-%s-%s-01', $context->getTraceId(), $context->getSpanId()),
            $response->headers->get(TraceResponsePropagator::TRACERESPONSE)
        );

        $kernel->terminate($request, $response);
        $this->assertCount(1, $this->storage);
    }

    public function test_traceresponse_is_not_set_on_a_sub_request_response(): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher());

        $response = $kernel->handle(new Request(), HttpKernelInterface::SUB_REQUEST);

        $this->assertFalse($response->headers->has(TraceResponsePropagator::TRACERESPONSE));
    }

    public function test_traceresponse_names_the_request_handle_returned_for_when_a_nested_one_is_still_attached(): void
    {
        /** @var \ArrayObject<string, mixed> $inner */
        $inner = new \ArrayObject();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($inner): void {
            if ('/inner' === $event->getRequest()->getPathInfo()) {
                return;
            }
            $inner['request'] = Request::create('/inner');
            $inner['response'] = $event->getKernel()->handle($inner['request']);
        });
        $kernel = $this->getHttpKernel($dispatcher);
        $request = Request::create('/outer');

        $response = $kernel->handle($request);

        $context = $request->attributes->get(SpanInterface::class)->getContext();
        $this->assertSame(
            sprintf('00-%s-%s-01', $context->getTraceId(), $context->getSpanId()),
            $response->headers->get(TraceResponsePropagator::TRACERESPONSE)
        );
        $this->assertInstanceOf(Request::class, $inner['request']);
        $this->assertInstanceOf(Response::class, $inner['response']);
        $kernel->terminate($inner['request'], $inner['response']);
        $kernel->terminate($request, $response);
    }

    public static function sharedCacheResponses(): array
    {
        return [
            'public, max-age' => [static fn () => (new Response('Hello'))->setPublic()->setMaxAge(60)],
            'public redirect' => [static fn () => (new Response('', Response::HTTP_TEMPORARY_REDIRECT))->setPublic()->setMaxAge(3600)],
            's-maxage' => [static fn () => (new Response('', Response::HTTP_NO_CONTENT))->setSharedMaxAge(60)],
            'CDN-Cache-Control' => [static fn () => new Response('Hello', Response::HTTP_OK, ['CDN-Cache-Control' => 'max-age=600'])],
            'Surrogate-Control max-age' => [static fn () => new Response('Hello', Response::HTTP_OK, ['Surrogate-Control' => 'max-age=600'])],
            'Surrogate-Control max-age on a second line' => [static fn () => new Response('Hello', Response::HTTP_OK, ['Surrogate-Control' => ['content="ESI/1.0"', 'max-age=60']])],
        ];
    }

    /**
     * @dataProvider sharedCacheResponses
     */
    public function test_traceresponse_is_not_set_on_a_response_a_shared_cache_may_store(\Closure $controller): void
    {
        $kernel = $this->getHttpKernel(new EventDispatcher(), $controller);
        $request = new Request();

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $this->assertFalse($response->headers->has(TraceResponsePropagator::TRACERESPONSE));
    }

    public function test_traceresponse_names_the_main_request_when_it_is_handled_again_as_a_sub_request(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            if ($event->isMainRequest()) {
                $event->getKernel()->handle($event->getRequest(), HttpKernelInterface::SUB_REQUEST);
            }
        });
        $kernel = $this->getHttpKernel($dispatcher);
        $request = new Request();

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $server = array_values(array_filter($this->storage->getArrayCopy(), static fn ($span) => SpanKind::KIND_SERVER === $span->getKind()));
        $this->assertCount(1, $server);
        $this->assertSame(
            sprintf('00-%s-%s-01', $server[0]->getTraceId(), $server[0]->getSpanId()),
            $response->headers->get(TraceResponsePropagator::TRACERESPONSE)
        );
    }

    /**
     * A dispatcher whose request listener reads the request, as the router listener of an application does.
     *
     * @param callable(Request): mixed $read
     */
    private function dispatcherReading(callable $read): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($read): void {
            $read($event->getRequest());
        });

        return $dispatcher;
    }

    private function getHttpKernel(EventDispatcherInterface $eventDispatcher, $controller = null, ?RequestStack $requestStack = null, array $arguments = []): HttpKernel
    {
        $controller ??= fn () => new Response('Hello');

        $controllerResolver = $this->createMock(ControllerResolverInterface::class);
        $controllerResolver
            ->method('getController')
            ->willReturn($controller);

        $argumentResolver = $this->createMock(ArgumentResolverInterface::class);
        $argumentResolver
            ->method('getArguments')
            ->willReturn($arguments);

        return new HttpKernel($eventDispatcher, $controllerResolver, $requestStack, $argumentResolver);
    }
}
