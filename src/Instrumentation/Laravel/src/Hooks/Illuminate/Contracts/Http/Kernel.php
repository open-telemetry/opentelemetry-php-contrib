<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Illuminate\Contracts\Http;

use Http\Discovery\Psr17FactoryDiscovery;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Hook;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\PostHookTrait;
use OpenTelemetry\Contrib\Instrumentation\Laravel\LaravelConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Laravel\LaravelInstrumentation;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Propagators\HeadersPropagator;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Propagators\ResponsePropagationSetter;
use OpenTelemetry\SemConv\Attributes\ClientAttributes;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Attributes\UserAgentAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** @psalm-suppress UnusedClass */
class Kernel implements Hook
{
    use PostHookTrait;

    private ?UriFactoryInterface $uriFactory = null;

    #[\Override]
    public function instrument(
        LaravelConfiguration $configuration,
        HookManagerInterface $hookManager,
        InstrumentationContext $context,
    ): void {
        $tracer = $context->tracerProvider->getTracer(
            LaravelInstrumentation::buildProviderName('http', 'kernel'),
            schemaUrl: Version::VERSION_1_24_0->url(),
        );

        $this->hookHandle($hookManager, $configuration, $context, $tracer);
    }

    /** @psalm-suppress ArgumentTypeCoercion,PossiblyUnusedReturnValue */
    protected function hookHandle(
        HookManagerInterface $hookManager,
        LaravelConfiguration $configuration,
        InstrumentationContext $context,
        TracerInterface $tracer,
    ): void {
        $hookManager->hook(
            KernelContract::class,
            'handle',
            preHook: function (KernelContract $kernel, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($configuration, $context, $tracer) {
                $parent = Context::getCurrent();
                $request = ($params[0] instanceof Request) ? $params[0] : null;
                // Read from a copy: see probe().
                $probe = $request ? $this->probe($request) : null;
                $method = $probe ? $this->httpMethod($probe) : null;
                // A method the request rejects is named as the HTTP conventions name an unknown one, to keep it low cardinality.
                $spanMethod = $request ? ($method ?? 'HTTP') : 'unknown';
                /** @psalm-suppress ArgumentTypeCoercion */
                $spanBuilder = $tracer
                    ->spanBuilder($spanMethod)
                    ->setSpanKind(SpanKind::KIND_SERVER)
                    ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, sprintf('%s::%s', $class, $function))
                    ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
                    ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno);

                if ($request) {
                    /** @phan-suppress-next-line PhanAccessMethodInternal */
                    $parent = $context->propagator->extract($request, HeadersPropagator::instance());
                    // Psalm does not see that $probe is set whenever $request is.
                    /** @psalm-suppress PossiblyNullReference */
                    // An empty host is one that was rejected before the copy was made: host() throws once only.
                    $host = $this->read(static fn () => $probe->host()) ?: null;
                    // fullUrl() embeds the host, so there is no URL to report for a host Laravel rejects.
                    /** @psalm-suppress PossiblyNullReference */
                    $fullUrl = $host === null ? null : $this->read(static fn () => $probe->fullUrl());
                    $query = $request->getQueryString();
                    // Without a full URL, the path and the query are sanitized as a relative reference.
                    $uri = $this->sanitize(
                        $configuration->getHttpConfig()->sanitizer,
                        $fullUrl ?? $this->httpPath($request) . ($query === null ? '' : '?' . $query),
                    );
                    /** @psalm-suppress PossiblyNullReference */
                    $spanBuilder
                        ->setParent($parent)
                        // The URL and the query are reported only as sanitized, and not at all when that fails.
                        ->setAttribute(UrlAttributes::URL_FULL, $fullUrl === null || $uri === null ? null : (string) $uri)
                        ->setAttribute(UrlAttributes::URL_QUERY, $uri?->getQuery() ?: null)
                        ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $method ?? HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER)
                        // The method of the request line, which the override does not change.
                        ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL, $method === null ? $probe->getRealMethod() : null)
                        ->setAttribute(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE, $request->header('Content-Length'))
                        ->setAttribute(UrlAttributes::URL_SCHEME, $this->read(static fn () => $probe->getScheme()))
                        ->setAttribute(NetworkAttributes::NETWORK_PROTOCOL_VERSION, $request->getProtocolVersion())
                        ->setAttribute(NetworkAttributes::NETWORK_PEER_ADDRESS, $request->server('REMOTE_ADDR'))
                        ->setAttribute(UrlAttributes::URL_PATH, $this->httpPath($request))
                        ->setAttribute(ServerAttributes::SERVER_ADDRESS, $host)
                        ->setAttribute(ServerAttributes::SERVER_PORT, $this->read(static fn () => $probe->getPort()))
                        ->setAttribute(ClientAttributes::CLIENT_PORT, $request->server('REMOTE_PORT'))
                        ->setAttribute(ClientAttributes::CLIENT_ADDRESS, $this->read(static fn () => $probe->ip()))
                        ->setAttribute(UserAgentAttributes::USER_AGENT_ORIGINAL, $request->userAgent());

                    $span = $spanBuilder->startSpan();
                    $request->attributes->set(SpanInterface::class, $span);
                } else {
                    $span = $spanBuilder->startSpan();
                }

                Context::storage()->attach($span->storeInContext($parent));

                return [$request];
            },
            postHook: function (KernelContract $kernel, array $params, ?Response $response, ?Throwable $exception) use ($context) {
                $scope = Context::storage()->scope();
                if (!$scope) {
                    return;
                }
                $span = Span::fromContext($scope->context());

                $request = ($params[0] instanceof Request) ? $params[0] : null;
                $route = $request?->route();

                if ($request && $route instanceof Route) {
                    // handle() has returned, so Laravel has made its checks and the request can be read directly.
                    $span->updateName(($this->httpMethod($request) ?? 'HTTP') . ' /' . ltrim($route->uri, '/'));
                    $span->setAttribute(HttpAttributes::HTTP_ROUTE, $route->uri);
                }

                if ($response) {
                    if ($response->getStatusCode() >= 500) {
                        $span->setStatus(StatusCode::STATUS_ERROR);
                    }
                    $span->setAttributes([
                        HttpAttributes::HTTP_RESPONSE_STATUS_CODE => $response->getStatusCode(),
                        NetworkAttributes::NETWORK_PROTOCOL_VERSION => $response->getProtocolVersion(),
                        HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE => $response->headers->has('Content-Length')
                            ? (int) $response->headers->get('Content-Length')
                            : null,
                    ]);

                    $context->responsePropagator->inject($response, ResponsePropagationSetter::instance(), $scope->context());
                }

                $this->endSpan($exception);
            }
        );
    }

    private function httpPath(Request $request): string
    {
        return $request->getBaseUrl() . $request->getPathInfo();
    }

    /**
     * Returns the method, or null when the request rejects it, as it does an invalid method override.
     *
     * In the pre hook, pass the copy from probe().
     */
    private function httpMethod(Request $request): ?string
    {
        return $this->read(static fn () => $request->method());
    }

    /**
     * Returns the sanitized URI, or null when the URL cannot be parsed or sanitized.
     */
    private function sanitize(UriSanitizer $sanitizer, string $url): ?UriInterface
    {
        try {
            $this->uriFactory ??= Psr17FactoryDiscovery::findUriFactory();

            return $sanitizer->sanitize($this->uriFactory->createUri($url));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns a copy of the request to read span attributes from.
     *
     * Request validates the host, the method override and the forwarded headers once: the first
     * call to a getter such as getHost() throws for a bad value, and later calls return a fallback.
     * The application relies on that first exception to reject the request. An exception thrown in
     * a hook never reaches it, so reading the request itself here would use up the check and let
     * the request through. Reading a copy leaves the request's own check for the application.
     */
    private function probe(Request $request): Request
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
    private function read(callable $getter): mixed
    {
        try {
            return $getter();
        } catch (Throwable) {
            return null;
        }
    }
}
