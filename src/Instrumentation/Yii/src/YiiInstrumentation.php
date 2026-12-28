<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Yii;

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
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use yii\base\Controller as BaseController;
use yii\base\InlineAction;
use yii\web\Application;
use yii\web\Controller;
use yii\web\HttpException;
use yii\web\Request;
use yii\web\Response;

class YiiInstrumentation
{
    public const NAME = 'yii';

    public static function register(): void
    {
        $instrumentation = new CachedInstrumentation(
            'io.opentelemetry.contrib.php.yii',
            null,
            'https://opentelemetry.io/schemas/1.38.0'
        );

        hook(
            Application::class,
            'handleRequest',
            pre: static function (
                Application $application,
                array $params,
                string $class,
                string $function,
                ?string $filename,
                ?int $lineno,
            ) use ($instrumentation) : void {
                $request = $application->getRequest();
                $parent = Globals::propagator()->extract($request, RequestPropagationGetter::instance());

                /** @psalm-suppress ArgumentTypeCoercion */
                $spanBuilder = $instrumentation
                    ->tracer()
                    ->spanBuilder(sprintf('%s', $request->getMethod()))
                    ->setParent($parent)
                    ->setSpanKind(SpanKind::KIND_SERVER)
                    ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, sprintf('%s::%s', $class, $function))
                    ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
                    ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno)
                    ->setAttribute(UrlAttributes::URL_FULL, $request->getAbsoluteUrl())
                    ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $request->getMethod())
                    ->setAttribute(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE, $request->getHeaders()->get('Content-Length', null, true))
                    ->setAttribute(UrlAttributes::URL_SCHEME, $request->getIsSecureConnection() ? 'https' : 'http');

                $span = $spanBuilder->startSpan();

                Context::storage()->attach($span->storeInContext($parent));
            },
            post: static function (
                Application $application,
                array $params,
                ?Response $response,
                ?\Throwable $exception
            ): void {
                $scope = Context::storage()->scope();
                if (!$scope) {
                    return;
                }
                $scope->detach();

                $span = Span::fromContext($scope->context());

                if ($response) {
                    $statusCode = $response->getStatusCode();
                    $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);
                    $span->setAttribute(NetworkAttributes::NETWORK_PROTOCOL_VERSION, $response->version);
                    $span->setAttribute(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE, YiiInstrumentation::getResponseLength($response));

                    $headers = $response->getHeaders();

                    foreach ((array) (get_cfg_var('otel.instrumentation.http.response_headers') ?: []) as $header) {
                        if ($headers->has($header)) {
                            /** @psalm-suppress ArgumentTypeCoercion */
                            $span->setAttribute(sprintf('http.response.header.%s', strtr(strtolower($header), ['-' => '_'])), $headers->get($header, null, true));
                        }
                    }

                    if ($statusCode >= 500) {
                        $span->setStatus(StatusCode::STATUS_ERROR);
                        $span->setAttribute(ErrorAttributes::ERROR_TYPE, (string) $statusCode);
                    }

                    $prop = Globals::responsePropagator();
                    $prop->inject($response, ResponsePropagationSetter::instance(), $scope->context());
                }

                if ($exception) {
                    $span->recordException($exception);

                    // Yii answers an HttpException with its status code. A code it can't send, or any other exception, is a 500
                    $statusCode = $exception instanceof HttpException ? (int) $exception->statusCode : 0;
                    $isStatusCode = $statusCode >= 100 && $statusCode < 600;
                    if ($isStatusCode) {
                        $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);
                    }
                    if (!$isStatusCode || $statusCode >= 500) {
                        $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                        $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception::class);
                    }
                }

                $span->end();
            }
        );

        hook(
            Controller::class,
            'beforeAction',
            pre: static function (
                BaseController $controller,
                array $params,
                string $class,
                string $function,
                ?string $filename,
                ?int $lineno,
            ) : void {
                $action = $params[0] ?? null;
                $scope = Context::storage()->scope();
                if (!$action || !$scope) {
                    return;
                }

                $span = Span::fromContext($scope->context());
                $actionName = $action instanceof InlineAction ? $action->actionMethod : $action->id;
                $route = YiiInstrumentation::normalizeRouteName(get_class($controller), $actionName);

                // Get the HTTP method from the request
                // (Controller::$request exists since Yii 2.0.36, so ask for it with hasProperty())
                $request = $controller->hasProperty('request') ? $controller->request : null;
                $method = $request instanceof Request ? $request->getMethod() : null;

                if ($method !== null) {
                    /** @psalm-suppress ArgumentTypeCoercion */
                    // Update span name to follow OpenTelemetry HTTP naming convention: {http.method} {http.route}
                    $span->updateName(sprintf('%s %s', $method, $route));
                }
                $span->setAttribute(HttpAttributes::HTTP_ROUTE, $route);
            },
            post: null
        );
    }

    protected static function getResponseLength(Response $response): ?string
    {
        $headerValue = $response->getHeaders()->get('Content-Length', null, true);
        if (is_string($headerValue)) {
            return $headerValue;
        }

        if ($response->content != null) {
            return (string) (strlen($response->content));
        }

        return null;
    }

    protected static function normalizeRouteName(string $controllerClassName, string $actionName): string
    {
        $lastSegment = strrchr($controllerClassName, '\\');

        if ($lastSegment === false) {
            return $controllerClassName . '.' . $actionName;
        }

        return substr($lastSegment, 1) . '.' . $actionName;
    }
}
