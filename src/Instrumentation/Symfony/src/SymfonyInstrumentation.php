<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Symfony;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextKeyInterface;
use function OpenTelemetry\Instrumentation\hook;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Attributes\UserAgentAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** @psalm-suppress UnusedClass */
final class SymfonyInstrumentation
{
    public const NAME = 'symfony';

    public static function register(): void
    {
        $instrumentation = new CachedInstrumentation(
            'io.opentelemetry.contrib.php.symfony',
            null,
            Version::VERSION_1_38_0->url(),
        );

        /** @psalm-suppress UnusedFunctionCall */
        hook(
            HttpKernel::class,
            'handle',
            pre: static function (
                HttpKernel $kernel,
                array $params,
                string $class,
                string $function,
                ?string $filename,
                ?int $lineno,
            ) use ($instrumentation): array {
                $request = ($params[0] instanceof Request) ? $params[0] : null;
                $type = $params[1] ?? HttpKernelInterface::MAIN_REQUEST;
                // Read from a copy: see probe().
                $probe = $request ? self::probe($request) : null;
                $method = $probe ? self::method($probe) : null;
                // A method the request rejects is named as the HTTP conventions name an unknown one, to keep it low cardinality.
                $spanMethod = $request ? ($method ?? 'HTTP') : 'unknown';
                $controller = $request?->attributes?->get('_controller');

                if (!is_callable($controller, true, $controllerName)) {
                    $controllerName = 'sub-request';
                }

                $name = ($type === HttpKernelInterface::SUB_REQUEST)
                    ? sprintf('%s %s', $spanMethod, $controllerName)
                    : $spanMethod;
                /** @psalm-suppress ArgumentTypeCoercion */
                $builder = $instrumentation
                    ->tracer()
                    ->spanBuilder($name)
                    ->setSpanKind(($type === HttpKernelInterface::SUB_REQUEST) ? SpanKind::KIND_INTERNAL : SpanKind::KIND_SERVER)
                    ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, sprintf('%s::%s', $class, $function))
                    ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
                    ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno);

                $parent = Context::getCurrent();
                if ($request) {
                    $parent = Globals::propagator()->extract($request, RequestPropagationGetter::instance());
                    // Psalm does not see that $probe is set whenever $request is.
                    /** @psalm-suppress PossiblyNullReference */
                    // An empty host is one that was rejected before the copy was made: getHost() throws once only.
                    $host = self::read(static fn () => $probe->getHost()) ?: null;
                    /** @psalm-suppress PossiblyNullReference */
                    $span = $builder
                        ->setParent($parent)
                        // getUri() embeds the host, so there is no URL to report for a host Symfony rejects.
                        ->setAttribute(UrlAttributes::URL_FULL, $host === null ? null : self::read(static fn () => $probe->getUri()))
                        ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $method ?? HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER)
                        // The method of the request line, which the override does not change.
                        ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL, $method === null ? $probe->getRealMethod() : null)
                        ->setAttribute(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE, $request->headers->get('Content-Length'))
                        ->setAttribute(UrlAttributes::URL_SCHEME, self::read(static fn () => $probe->getScheme()))
                        ->setAttribute(UrlAttributes::URL_PATH, self::read(static fn () => $probe->getPathInfo()))
                        ->setAttribute(UserAgentAttributes::USER_AGENT_ORIGINAL, $request->headers->get('User-Agent'))
                        ->setAttribute(ServerAttributes::SERVER_ADDRESS, $host)
                        ->setAttribute(ServerAttributes::SERVER_PORT, self::read(static fn () => $probe->getPort()))
                        ->startSpan();
                    $request->attributes->set(SpanInterface::class, $span);
                    if ($type !== HttpKernelInterface::SUB_REQUEST) {
                        self::mainRequestSpans()[$request] = $span;
                    }
                } else {
                    $span = $builder->startSpan();
                }
                if ($request && $type === HttpKernelInterface::SUB_REQUEST) {
                    self::subRequests()[$request] = true;
                }
                $context = $span->storeInContext($parent)
                    ->with(self::handledSpan(), $span)
                    ->with(self::handleCall(), new \stdClass());
                if ($type !== HttpKernelInterface::SUB_REQUEST) {
                    $context = $context->with(self::mainRequestSpan(), $span);
                }
                Context::storage()->attach($context);

                return [$request];
            },
            post: static function (
                HttpKernel $kernel,
                array $params,
                ?Response $response,
                ?\Throwable $exception
            ): void {
                $scope = Context::storage()->scope();
                if (null === $scope) {
                    return;
                }
                $type = $params[1] ?? HttpKernelInterface::MAIN_REQUEST;
                $isSubRequest = ($type === HttpKernelInterface::SUB_REQUEST);

                // MAIN_REQUEST without exception: terminate() ends the span. The response is sent
                // before terminate() runs, so traceresponse has to be added here.
                if (!$isSubRequest && null === $exception) {
                    // Not the span on top: a main request handled inside this one can still be attached.
                    $request = ($params[0] instanceof Request) ? $params[0] : null;
                    $span = null !== $request ? (self::mainRequestSpans()[$request] ?? null) : null;
                    if (null !== $response && $span instanceof SpanInterface && !self::sharedCacheMayStore($response)) {
                        Globals::responsePropagator()->inject(
                            $response,
                            ResponsePropagationSetter::instance(),
                            $span->storeInContext($scope->context()),
                        );
                    }

                    return;
                }

                $span = $scope->context()->get(self::handledSpan());
                $call = $scope->context()->get(self::handleCall());
                if ($span instanceof SpanInterface && is_object($call)) {
                    self::detachScopesOf(self::handleCall(), $call);
                } else {
                    $span = Span::fromContext($scope->context());
                    $scope->detach();
                }

                // Record exception if present
                if (null !== $exception) {
                    $span->recordException($exception);
                    $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                }

                // Remaining cases are sub-requests and main requests with an
                // exception, which terminate() will not handle: end the span here.
                if ($isSubRequest && null !== $response) {
                    $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $response->getStatusCode());
                }
                $span->end();
            }
        );

        /** @psalm-suppress UnusedFunctionCall */
        hook(
            HttpKernel::class,
            'terminate',
            post: static function (
                HttpKernel $kernel,
                array $params,
                ?\Throwable $exception
            ): void {
                $scope = Context::storage()->scope();
                if (null === $scope) {
                    return;
                }
                $request = ($params[0] instanceof Request) ? $params[0] : null;
                // terminate() can be called for a sub-request while its main request is still running.
                if (null !== $request && isset(self::subRequests()[$request]) && !isset(self::mainRequestSpans()[$request])) {
                    return;
                }
                $span = $scope->context()->get(self::mainRequestSpan());
                $call = $scope->context()->get(self::handleCall());
                if (!$span instanceof SpanInterface || !is_object($call)) {
                    return;
                }
                self::detachScopesOf(self::handleCall(), $call);

                $response = ($params[1] instanceof Response) ? $params[1] : null;
                if (null !== $request) {
                    $routeName = $request->attributes->get('_route', '');

                    if ('' !== $routeName) {
                        // handle() has returned, so Symfony has made its checks and the request can be read directly.
                        /** @psalm-suppress ArgumentTypeCoercion */
                        $span
                            ->updateName(sprintf('%s %s', self::method($request) ?? 'HTTP', $routeName))
                            ->setAttribute(HttpAttributes::HTTP_ROUTE, $routeName);
                    }
                }

                if (null !== $exception) {
                    $span->recordException($exception);
                    if (null !== $response && $response->getStatusCode() >= Response::HTTP_INTERNAL_SERVER_ERROR) {
                        $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                    }
                }

                if (null === $response) {
                    $span->end();

                    return;
                }

                if ($response->getStatusCode() >= Response::HTTP_INTERNAL_SERVER_ERROR) {
                    $span->setStatus(StatusCode::STATUS_ERROR);
                }
                $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $response->getStatusCode());
                $span->setAttribute(NetworkAttributes::NETWORK_PROTOCOL_VERSION, $response->getProtocolVersion());
                $contentLength = $response->headers->get('Content-Length');
                /** @psalm-suppress PossiblyFalseArgument */
                if (null === $contentLength && is_string($response->getContent())) {
                    $contentLength = \strlen($response->getContent());
                }

                $span->setAttribute(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE, $contentLength);

                $span->end();
            }
        );

        /** @psalm-suppress UnusedFunctionCall */
        hook(
            HttpKernel::class,
            'handleThrowable',
            pre: static function (
                HttpKernel $_kernel,
                array $params,
                string $_class,
                string $_function,
                ?string $_filename,
                ?int $_lineno,
            ): array {
                /** @var \Throwable $throwable */
                $throwable = $params[0];

                Span::getCurrent()
                    ->recordException($throwable);

                return $params;
            },
        );
    }

    private static function mainRequestSpan(): ContextKeyInterface
    {
        static $key = null;

        return $key ??= Context::createKey(self::class . '::mainRequestSpan');
    }

    private static function handledSpan(): ContextKeyInterface
    {
        static $key = null;

        return $key ??= Context::createKey(self::class . '::handledSpan');
    }

    /**
     * Holds an object unique to each handle() call. The span cannot tell calls apart: a no-op tracer
     * gives a sub-request the span of its main request.
     */
    private static function handleCall(): ContextKeyInterface
    {
        static $key = null;

        return $key ??= Context::createKey(self::class . '::handleCall');
    }

    /**
     * The requests handled as a sub-request.
     *
     * @return \WeakMap<Request, true>
     */
    private static function subRequests(): \WeakMap
    {
        static $map = null;

        /** @var \WeakMap<Request, true> */
        return $map ??= new \WeakMap();
    }

    /**
     * Detaches the scope handle() attached, and any scope the application left on top of it.
     *
     * A context made from the one handle() attached keeps its value under the key, so every scope from
     * the top down to handle()'s own holds it, and the scope below handle()'s does not.
     */
    private static function detachScopesOf(ContextKeyInterface $key, object $value): void
    {
        while (($scope = Context::storage()->scope()) !== null && $scope->context()->get($key) === $value) {
            $scope->detach();
        }
    }

    /**
     * The span of each request handled as a main request. The request's SpanInterface attribute is
     * replaced if the same request is handled again as a sub-request.
     *
     * @return \WeakMap<Request, SpanInterface>
     */
    private static function mainRequestSpans(): \WeakMap
    {
        static $map = null;

        /** @var \WeakMap<Request, SpanInterface> */
        return $map ??= new \WeakMap();
    }

    /**
     * Whether the response says a shared cache, a CDN included, may store it and hand its propagation
     * headers to everyone it is served to. HttpCache's default_ttl is applied after handle() returns.
     */
    private static function sharedCacheMayStore(Response $response): bool
    {
        return $response->isCacheable()
            || $response->headers->hasCacheControlDirective('public')
            || $response->headers->hasCacheControlDirective('s-maxage')
            || $response->headers->has('CDN-Cache-Control')
            || str_contains(strtolower(implode(',', $response->headers->all('Surrogate-Control'))), 'max-age');
    }

    /**
     * Returns a copy of the request to read span attributes from.
     *
     * Request validates the host, the method override and the forwarded headers once: the first
     * call to a getter such as getHost() throws for a bad value, and later calls return a fallback.
     * Symfony relies on that first exception reaching the kernel to reject the request. An exception
     * thrown in a hook is discarded, so reading the request itself here would use up the check and
     * let the request through. Reading a copy leaves the request's own check for Symfony.
     */
    private static function probe(Request $request): Request
    {
        return clone $request;
    }

    /**
     * Returns the value, or null when the request fails the validation the getter triggers.
     *
     * @template T
     * @param callable(): T $getter
     * @return T|null
     */
    private static function read(callable $getter): mixed
    {
        try {
            return $getter();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Returns the method, or null when the request rejects it, as it does an invalid method override.
     *
     * In the pre hook, pass the copy from probe().
     */
    private static function method(Request $request): ?string
    {
        return self::read(static fn () => $request->getMethod());
    }
}
