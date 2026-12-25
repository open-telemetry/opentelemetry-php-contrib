<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\CodeIgniter;

use CodeIgniter\CodeIgniter;
use CodeIgniter\Config\Services;
use CodeIgniter\Exceptions\HTTPExceptionInterface;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponsableInterface;
use CodeIgniter\HTTP\ResponseInterface;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use function OpenTelemetry\Instrumentation\hook;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Attributes\UserAgentAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;

class CodeIgniterInstrumentation
{
    public const NAME = 'codeigniter';

    // Store the HTTP method for use in the post hook
    private static $httpMethod = 'unknown';

    /** @psalm-api */
    public static function register(): void
    {
        $instrumentation = new CachedInstrumentation(
            'io.opentelemetry.contrib.php.codeigniter',
            null,
            'https://opentelemetry.io/schemas/1.38.0',
        );

        // The method that creates request/response/controller objects is in the same class as the method
        // that handles them, and they are not passed as method parameters, but rather stored in private
        // properties, thus reflection is required to read them.
        $reflectedIgniter = new \ReflectionClass(CodeIgniter::class);
        $requestProperty = $reflectedIgniter->getProperty('request');
        $controllerProperty = $reflectedIgniter->getProperty('controller');
        $controllerMethodProperty = $reflectedIgniter->getProperty('method');

        /** @psalm-suppress UnusedFunctionCall */
        hook(
            CodeIgniter::class,
            'handleRequest',
            pre: static function (
                CodeIgniter $igniter,
                array $params,
                string $class,
                string $function,
                ?string $filename,
                ?int $lineno,
            ) use ($instrumentation, $requestProperty): void {
                $extractedRequest = $requestProperty->getValue($igniter);
                $request = ($extractedRequest instanceof RequestInterface) ? $extractedRequest : null;

                // Get the HTTP method from the request and store it for later use
                self::$httpMethod = $request?->getMethod() ?? $_SERVER['REQUEST_METHOD'] ?? 'unknown';
                /** @psalm-suppress ArgumentTypeCoercion,DeprecatedMethod */
                $spanBuilder = $instrumentation
                    ->tracer()
                    /** @phan-suppress-next-line PhanDeprecatedFunction */
                    ->spanBuilder(\sprintf('%s', self::$httpMethod))
                    ->setSpanKind(SpanKind::KIND_SERVER)
                    ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, sprintf('%s::%s', $class, $function))
                    ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
                    ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno);

                $parent = Context::getCurrent();

                if ($request) {
                    $parent = Globals::propagator()->extract($request, RequestPropagationGetter::instance());

                    $spanBuilder = $spanBuilder->setParent($parent)
                        ->setAttribute(UrlAttributes::URL_FULL, (string) $request->getUri())
                        ->setAttribute(UrlAttributes::URL_PATH, $request->getUri()->getPath())
                        /** @phan-suppress-next-line PhanDeprecatedFunction */
                        ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $request->getMethod())
                        ->setAttribute(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE, $request->getHeaderLine('Content-Length'))
                        ->setAttribute(UserAgentAttributes::USER_AGENT_ORIGINAL, $request->getHeaderLine('User-Agent'))
                        ->setAttribute(ServerAttributes::SERVER_ADDRESS, $request->getUri()->getHost())
                        ->setAttribute(ServerAttributes::SERVER_PORT, $request->getUri()->getPort())
                        ->setAttribute(UrlAttributes::URL_SCHEME, $request->getUri()->getScheme());
                }

                $span = $spanBuilder->startSpan();

                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (
                CodeIgniter $igniter,
                array $params,
                ?ResponseInterface $response,
                ?\Throwable $exception
            ) use ($controllerProperty, $controllerMethodProperty): void {
                $scope = Context::storage()->scope();
                if (!$scope) {
                    return;
                }
                $scope->detach();

                $span = Span::fromContext($scope->context());

                if ($response) {
                    /** @psalm-suppress DeprecatedMethod */
                    /** @phan-suppress-next-line PhanDeprecatedFunction */
                    $statusCode = $response->getStatusCode();
                    $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);
                    $span->setAttribute(NetworkAttributes::NETWORK_PROTOCOL_VERSION, $response->getProtocolVersion());
                    $span->setAttribute(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE, CodeIgniterInstrumentation::getResponseLength($response));

                    foreach ((array) (get_cfg_var('otel.instrumentation.http.response_headers') ?: []) as $header) {
                        if ($response->hasHeader($header)) {
                            /** @psalm-suppress ArgumentTypeCoercion */
                            $span->setAttribute(sprintf('http.response.header.%s', strtolower($header)), $response->getHeaderLine($header));
                        }
                    }

                    if ($statusCode >= 500) {
                        $span->setStatus(StatusCode::STATUS_ERROR);
                        $span->setAttribute(ErrorAttributes::ERROR_TYPE, (string) $statusCode);
                    }

                    $prop = Globals::responsePropagator();
                    $prop->inject($response, ResponsePropagationSetter::instance(), $scope->context());
                }

                $controller = $controllerProperty->getValue($igniter);
                $controllerClassName = CodeIgniterInstrumentation::getControllerClassName($controller);
                $controllerMethod = $controllerMethodProperty->getValue($igniter);

                if ($controllerClassName !== null && is_string($controllerMethod)) {
                    $routeName = CodeIgniterInstrumentation::normalizeRouteName($controllerClassName, $controllerMethod);
                    $span->setAttribute(HttpAttributes::HTTP_ROUTE, $routeName);
                    $span->updateName(sprintf('%s %s', self::$httpMethod, $routeName));
                }

                if ($exception) {
                    $span->recordException($exception);

                    $statusCode = CodeIgniterInstrumentation::getStatusCode($exception);
                    if ($statusCode !== null) {
                        $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);
                    }
                    if ($statusCode === null || $statusCode >= 500) {
                        $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                        $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception::class);
                    }
                }

                $span->end();
            }
        );
    }

    /**
     * The status code CodeIgniter answers an exception with, or null for its error page with a 500.
     */
    protected static function getStatusCode(\Throwable $exception): ?int
    {
        if ($exception instanceof ResponsableInterface) {
            /** @psalm-suppress DeprecatedMethod */
            /** @phan-suppress-next-line PhanDeprecatedFunction */
            return $exception->getResponse()->getStatusCode();
        }
        if (!$exception instanceof HTTPExceptionInterface) {
            return null;
        }

        try {
            /** @psalm-suppress DeprecatedMethod */
            /** @phan-suppress-next-line PhanDeprecatedFunction */
            return Services::response(null, false)->setStatusCode((int) $exception->getCode())->getStatusCode();
        } catch (HTTPException) {
            return null;
        }
    }

    protected static function getControllerClassName(mixed $controller): ?string
    {
        if (is_object($controller)) {
            return get_class($controller);
        } elseif (is_string($controller)) {
            return $controller;
        }

        return null;
    }

    protected static function normalizeRouteName(string $controllerClassName, string $controllerMethod): string
    {
        $lastSegment = strrchr($controllerClassName, '\\');

        if ($lastSegment === false) {
            return $controllerClassName . '.' . $controllerMethod;
        }

        return substr($lastSegment, 1) . '.' . $controllerMethod;
    }

    protected static function getResponseLength(ResponseInterface $response): int
    {
        if ($response instanceof DownloadResponse) {
            return $response->getContentLength();
        }
        $body = $response->getBody();

        if (is_string($body)) {
            return strlen($body);
        }

        return 0;
    }
}
