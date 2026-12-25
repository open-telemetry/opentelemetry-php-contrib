<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\CakePHP\Hooks\Cake\Controller;

use Cake\Controller\Controller as CakeController;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Instrumentation\CakePHP\Hooks\CakeHook;
use OpenTelemetry\Contrib\Instrumentation\CakePHP\Hooks\CakeHookTrait;
use function OpenTelemetry\Instrumentation\hook;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use Throwable;

class Controller implements CakeHook
{
    use CakeHookTrait;

    public function instrument(): void
    {
        hook(
            CakeController::class,
            'invokeAction',
            pre: function (CakeController $app, array $params, string $class, string $function, ?string $filename, ?int $lineno) {
                $request = $app->getRequest();
                $request = $this->buildSpan($request, $class, $function, $filename, $lineno);
                $app->setRequest($request);
            },
            post: static function (CakeController $app, array $params, $return, ?Throwable $exception) {
                $scope = Context::storage()->scope();
                if (!$scope) {
                    return;
                }
                $scope->detach();
                $span = \OpenTelemetry\API\Trace\Span::fromContext($scope->context());
                if ($exception) {
                    $span->recordException($exception);
                    $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                    $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception::class);
                }
                $response = $app->getResponse();
                if ($response->getStatusCode() >= 500) {
                    $span->setStatus(StatusCode::STATUS_ERROR);
                    $span->setAttribute(ErrorAttributes::ERROR_TYPE, (string) $response->getStatusCode());
                }
                $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $response->getStatusCode());
                $span->setAttribute(NetworkAttributes::NETWORK_PROTOCOL_VERSION, $response->getProtocolVersion());
                $span->setAttribute(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE, $response->getHeaderLine('Content-Length'));

                $span->end();
            },
        );
    }
}
