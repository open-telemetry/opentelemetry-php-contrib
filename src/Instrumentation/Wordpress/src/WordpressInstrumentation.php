<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Wordpress;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\HttpConfig;
use OpenTelemetry\Contrib\Instrumentation\Wordpress\Configuration\WordpressConfiguration;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Attributes\UserAgentAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use Psr\Http\Message\UriInterface;
use Throwable;

/**
 * @phan-file-suppress PhanUndeclaredFunction
 */
class WordpressInstrumentation implements Instrumentation
{
    use LogsMessagesTrait;

    public const NAME = 'wordpress';

    public function register(HookManagerInterface $hookManager, ConfigProperties $configuration, InstrumentationContext $context): void
    {
        $wordpressConfiguration = $configuration->get(WordpressConfiguration::class) ?? new WordpressConfiguration();
        if (!$wordpressConfiguration->enabled) {
            return;
        }
        if (!extension_loaded('opentelemetry')) {
            self::logWarning('The opentelemetry extension must be loaded in order to autoload the OpenTelemetry Wordpress auto-instrumentation');

            return;
        }

        $tracer = $context->tracerProvider->getTracer(
            'io.opentelemetry.contrib.php.wordpress',
            schemaUrl: Version::VERSION_1_38_0->url(),
        );
        $httpConfig = HttpConfig::fromConfigProperties($configuration);

        // The root span ends after WordPress's shutdown action, which wp-settings.php registers
        // after wp_initial_constants(), and before the SDK flushes. The SDK queues its shutdown
        // again when shutdown starts, to run last. This runs before it, as the SDK isn't built
        // yet, so the end of the root span is queued ahead of the SDK's.
        /** @var SpanInterface|null $rootSpan set by the wp_initial_constants hook */
        $rootSpan = null;
        register_shutdown_function(static function () use (&$rootSpan): void {
            register_shutdown_function(static function () use (&$rootSpan): void {
                if ($rootSpan instanceof SpanInterface) {
                    self::endRootSpan($rootSpan);
                }
            });
        });

        self::_hook($hookManager, $tracer, 'WP', 'main', 'WP.main');
        self::_hook($hookManager, $tracer, 'WP', 'init', 'WP.init');
        self::_hook($hookManager, $tracer, 'WP', 'parse_request', 'WP.parse_request');
        self::_hook($hookManager, $tracer, 'WP', 'send_headers', 'WP.send_headers');
        self::_hook($hookManager, $tracer, 'WP', 'query_posts', 'WP.query_posts');
        self::_hook($hookManager, $tracer, 'WP', 'handle_404', 'WP.handle_404');
        self::_hook($hookManager, $tracer, 'WP', 'register_globals', 'WP.register_globals');
        self::_hook($hookManager, $tracer, null, 'get_single_template', 'get_single_template');
        $mysql = [DbAttributes::DB_SYSTEM_NAME => DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL];
        self::_hook($hookManager, $tracer, 'wpdb', 'db_connect', 'wpdb.db_connect', SpanKind::KIND_CLIENT, $mysql);
        self::_hook($hookManager, $tracer, 'wpdb', 'close', 'wpdb.close', SpanKind::KIND_CLIENT, $mysql);

        /**
         * Database class constructor
         */
        $hookManager->hook(
            class: 'wpdb',
            function: '__construct',
            preHook: static function ($object, ?array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer) {
                $span = self::builder($tracer, 'wpdb.__construct', $function, $class, $filename, $lineno)
                    //->setAttribute(TraceAttributes::DB_USER, $params[0] ?? 'unknown') //deprecated, no replacement
                    ->setAttribute(DbAttributes::DB_NAMESPACE, $params[2] ?? 'unknown')
                    ->setAttribute(DbAttributes::DB_SYSTEM_NAME, DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL)
                    ->startSpan();
                Context::storage()->attach($span->storeInContext(Context::getCurrent()));
            },
            postHook: static function ($object, ?array $params, mixed $return, ?Throwable $exception) {
                self::end($exception);
            }
        );

        /**
         * Create a span for every db query. This can get noisy, so could be turned off via config?
         */
        $captureDbQueryText = $wordpressConfiguration->captureDbQueryText;
        $hookManager->hook(
            class: 'wpdb',
            function: 'query',
            preHook: static function ($object, ?array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $captureDbQueryText) {
                $span = self::builder($tracer, 'wpdb.query', $function, $class, $filename, $lineno)
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->setAttribute(DbAttributes::DB_SYSTEM_NAME, DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL)
                    ->setAttribute(DbAttributes::DB_QUERY_TEXT, $captureDbQueryText ? ($params[0] ?? 'undefined') : null)
                    ->startSpan();
                Context::storage()->attach($span->storeInContext(Context::getCurrent()));
            },
            postHook: static function ($object, ?array $params, mixed $return, ?Throwable $exception) {
                self::end($exception);
            }
        );

        //wp_initial_constants is earliest hookable WordPress function that is run once. Here we use it to create the root span
        $hookManager->hook(
            class: null,
            function: 'wp_initial_constants',
            preHook: static function () use ($tracer, $context, $httpConfig, &$rootSpan) {
                $factory = new Psr17Factory();
                $request = (new ServerRequestCreator($factory, $factory, $factory, $factory))->fromGlobals();
                $parent = $context->propagator->extract($request->getHeaders());
                $uri = $httpConfig->sanitizer->sanitize($request->getUri());
                $contentLength = $request->getHeaderLine('Content-Length');
                $userAgent = $request->getHeaderLine('User-Agent');
                $method = in_array($request->getMethod(), $httpConfig->knownHttpMethods, true) ? $request->getMethod() : null;

                $span = $tracer
                    ->spanBuilder($method ?? 'HTTP')
                    ->setParent($parent)
                    ->setSpanKind(SpanKind::KIND_SERVER)
                    ->setAttribute(UrlAttributes::URL_SCHEME, $uri->getScheme())
                    ->setAttribute(UrlAttributes::URL_PATH, $uri->getPath())
                    ->setAttribute(UrlAttributes::URL_QUERY, $uri->getQuery() !== '' ? $uri->getQuery() : null)
                    ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $method ?? HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER)
                    ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL, $method === null ? $request->getMethod() : null)
                    ->setAttribute(NetworkAttributes::NETWORK_PROTOCOL_VERSION, $request->getProtocolVersion())
                    ->setAttribute(UserAgentAttributes::USER_AGENT_ORIGINAL, $userAgent !== '' ? $userAgent : null)
                    ->setAttribute(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE, $httpConfig->server->captureRequestBodySize && is_numeric($contentLength) ? (int) $contentLength : null)
                    ->setAttribute(ServerAttributes::SERVER_ADDRESS, $uri->getHost() !== '' ? $uri->getHost() : null)
                    ->setAttribute(ServerAttributes::SERVER_PORT, $uri->getHost() !== '' ? self::serverPort($uri) : null)
                    ->startSpan();
                Context::storage()->attach($span->storeInContext(Context::getCurrent()));
                $rootSpan = $span;
            }
        );
    }

    /**
     * Simple generic hook function which starts and ends a minimal span
     * @psalm-param SpanKind::KIND_* $spanKind
     */
    private static function _hook(HookManagerInterface $hookManager, TracerInterface $tracer, ?string $class, string $function, string $name, int $spanKind = SpanKind::KIND_INTERNAL, array $attributes = []): void
    {
        $hookManager->hook(
            class: $class,
            function: $function,
            preHook: static function ($object, ?array $params, ?string $class, string $function, ?string $filename, ?int $lineno) use ($tracer, $name, $spanKind, $attributes) {
                $span = self::builder($tracer, $name, $function, $class, $filename, $lineno)
                    ->setSpanKind($spanKind)
                    ->setAttributes($attributes)
                    ->startSpan();
                Context::storage()->attach($span->storeInContext(Context::getCurrent()));
            },
            postHook: static function ($object, ?array $params, mixed $return, ?Throwable $exception) {
                self::end($exception);
            }
        );
    }

    private static function builder(
        TracerInterface $tracer,
        string $name,
        string $function,
        ?string $class,
        ?string $filename,
        ?int $lineno,
    ): SpanBuilderInterface {
        $fqn = ($class !== null) ? sprintf('%s::%s', $class, $function) : $function;

        /** @psalm-suppress ArgumentTypeCoercion */
        return $tracer
            ->spanBuilder($name)
            ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, $fqn)
            ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
            ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno);
    }

    private static function end(?Throwable $exception): void
    {
        $scope = Context::storage()->scope();
        if (!$scope) {
            return;
        }
        $scope->detach();
        $span = Span::fromContext($scope->context());
        if ($exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        }

        $span->end();
    }

    private static function endRootSpan(SpanInterface $span): void
    {
        //@todo there could be other interesting settings from wordpress...
        function_exists('is_admin') && $span->setAttribute('wp.is_admin', is_admin());

        $statusCode = http_response_code();
        if (is_int($statusCode)) {
            $span->setAttribute(HttpIncubatingAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);
            if ($statusCode >= 500) {
                $span->setAttribute(ErrorAttributes::ERROR_TYPE, (string) $statusCode);
                $span->setStatus(StatusCode::STATUS_ERROR);
            }
        }

        $span->end();
        Context::storage()->scope()?->detach();
    }

    /**
     * PSR-7 drops the port when it is the scheme's default, but semconv wants it whenever
     * `server.address` is set.
     *
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.38.0/docs/http/http-spans.md#http-server-span
     */
    private static function serverPort(UriInterface $uri): int
    {
        return $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
    }
}
