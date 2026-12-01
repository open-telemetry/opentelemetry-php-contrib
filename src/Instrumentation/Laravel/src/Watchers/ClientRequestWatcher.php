<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Laravel\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Contrib\Instrumentation\Laravel\HttpMethod;
use OpenTelemetry\Contrib\Instrumentation\Laravel\LaravelInstrumentation;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ClientRequestWatcher extends Watcher
{
    /**
     * @var array<string, SpanInterface>
     */
    protected array $spans = [];

    public function __construct(
        private readonly InstrumentationContext $context,
    ) {
    }

    /**
     * @psalm-suppress UndefinedInterfaceMethod
     * @suppress PhanTypeArraySuspicious
     */
    #[\Override]
    public function register(Application $app): void
    {
        $app->afterResolving('events', function (Dispatcher $dispatcher) {
            $dispatcher->listen(RequestSending::class, [$this, 'recordRequest']);
            $dispatcher->listen(ConnectionFailed::class, [$this, 'recordConnectionFailed']);
            $dispatcher->listen(ResponseReceived::class, [$this, 'recordResponse']);
        });
    }

    /**
     * @psalm-suppress ArgumentTypeCoercion
     * @psalm-suppress PossiblyUnusedMethod
     * @suppress PhanEmptyFQSENInCallable,PhanUndeclaredFunctionInCallable
     */
    public function recordRequest(RequestSending $request): void
    {
        $parsedUrl = collect(parse_url($request->request->url()) ?: []);
        $processedUrl = vsprintf('%s://%s%s', [
            $parsedUrl->get('scheme', 'http'),
            $parsedUrl->get('host', ''),
            $parsedUrl->get('path', ''),
        ]);

        if ($parsedUrl->has('query')) {
            $processedUrl .= '?' . $parsedUrl->get('query', '');
        }

        $method = $request->request->method();

        $span = $this->context
            ->tracerProvider
            ->getTracer(
                LaravelInstrumentation::buildProviderName('http', 'client'),
                schemaUrl: Version::VERSION_1_45_0->url(),
            )
            ->spanBuilder(HttpMethod::forSpanName($method))
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttributes([
                HttpAttributes::HTTP_REQUEST_METHOD => HttpMethod::normalize($method),
                HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL => HttpMethod::original($method),
                UrlAttributes::URL_FULL => $processedUrl,
                UrlAttributes::URL_PATH => $parsedUrl['path'] ?? null,
                UrlAttributes::URL_SCHEME => $parsedUrl['scheme'] ?? null,
                ServerAttributes::SERVER_ADDRESS => $parsedUrl['host'] ?? null,
                ServerAttributes::SERVER_PORT => $parsedUrl['port'] ?? null,
            ])
            ->startSpan();
        $this->spans[$this->createRequestComparisonHash($request->request)] = $span;
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    public function recordConnectionFailed(ConnectionFailed $request): void
    {
        $requestHash = $this->createRequestComparisonHash($request->request);

        $span = $this->spans[$requestHash] ?? null;
        if (null === $span) {
            return;
        }

        $span->setStatus(StatusCode::STATUS_ERROR, 'Connection failed');
        $span->setAttribute(ErrorAttributes::ERROR_TYPE, $this->connectionErrorType($request));
        $span->end();

        unset($this->spans[$requestHash]);
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    public function recordResponse(ResponseReceived $request): void
    {
        $requestHash = $this->createRequestComparisonHash($request->request);

        $span = $this->spans[$requestHash] ?? null;
        if (null === $span) {
            return;
        }

        $span->setAttributes([
            HttpAttributes::HTTP_RESPONSE_STATUS_CODE => $request->response->status(),
            HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE => $request->response->header('Content-Length'),
        ]);

        $this->maybeRecordError($span, $request->response);
        $span->end();

        unset($this->spans[$requestHash]);
    }

    /**
     * Laravel 10 does not put the exception on the event.
     */
    private function connectionErrorType(ConnectionFailed $event): string
    {
        $exception = get_object_vars($event)['exception'] ?? null;

        return $exception instanceof \Throwable ? $exception::class : ErrorAttributes::ERROR_TYPE_VALUE_OTHER;
    }

    private function createRequestComparisonHash(Request $request): string
    {
        return sha1($request->method() . '|' . $request->url() . '|' . $request->body());
    }

    private function maybeRecordError(SpanInterface $span, Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        // HTTP status code 3xx is not really error
        // See https://www.rfc-editor.org/rfc/rfc9110.html#name-redirection-3xx
        if ($response->redirect()) {
            return;
        }

        $span->setStatus(
            StatusCode::STATUS_ERROR,
            HttpResponse::$statusTexts[$response->status()] ?? (string) $response->status()
        );
        $span->setAttribute(ErrorAttributes::ERROR_TYPE, (string) $response->status());
    }
}
