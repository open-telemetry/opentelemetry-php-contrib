<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function explode;
use function in_array;
use function is_string;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextKeyInterface;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\ExceptionAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use function preg_match;
use function preg_replace;
use Throwable;

/**
 * Records Redis operations as spans that follow the Redis semantic conventions.
 *
 * Every client's instrumentation reports through this class, so every client produces the same
 * telemetry. An instrumentation describes what the client does, with an {@see Operation} and an
 * {@see Endpoint}, and leaves the span name, kind and attributes to this class.
 *
 * To cover a client this package does not, write an `Instrumentation` for it that gets its tracer
 * from {@see self::create()}.
 *
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/redis.md
 */
final class RedisTracer
{
    public const NAME = 'io.opentelemetry.contrib.php.redis';

    private const DEFAULT_PORT = 6379;

    public function __construct(
        private readonly TracerInterface $tracer,
        private readonly RedisConfiguration $configuration,
    ) {
    }

    /**
     * The tracer for the instrumentation of one client, from what an `Instrumentation` is given to
     * register with. Null when there is nothing to register: this package is disabled, or the
     * client is.
     *
     * @param string $client what the client is called in configuration, such as `predis`. Lower case.
     */
    public static function create(string $client, ConfigProperties $configuration, InstrumentationContext $context): ?self
    {
        $config = $configuration->get(RedisConfiguration::class) ?? new RedisConfiguration();
        if (!$config instanceof RedisConfiguration || !$config->enabled || in_array($client, $config->disabledClients, true)) {
            return null;
        }

        return new self(
            $context->tracerProvider->getTracer(self::NAME, schemaUrl: Version::VERSION_1_45_0->url()),
            $config,
        );
    }

    /**
     * Starts a span for the operation and makes it the current one. Pass the scope it returns to
     * {@see self::end()} when the operation is over.
     *
     * Returns null, and starts nothing, when the call is part of an operation that is already being
     * reported. That is a call on a client whose own operation is still running, or on a client
     * that one sends its commands through: Predis can use Relay for its connection, and then both
     * clients' hooks see the same command. The outer span is the one that is kept.
     *
     * A call on any other client gets its span. An application can use a second client while the
     * first runs a callback, as in a Predis transaction.
     *
     * @param object $client the client the call is made on
     * @param string|null $function the client method that was called, as `Class::method`
     * @param list<object|class-string> $sendsThrough the clients that `$client` sends its commands
     *        through, whose calls are part of this operation. A class stands for all its
     *        instances, for when the instance cannot be told.
     */
    public function start(
        object $client,
        Operation $operation,
        ?Endpoint $endpoint = null,
        ?string $function = null,
        ?string $filename = null,
        ?int $lineno = null,
        array $sendsThrough = [],
    ): ?ContextStorageScopeInterface {
        $parent = Context::getCurrent();
        $reporting = $parent->get(self::reporting()) ?? [];
        foreach ($reporting as $reported) {
            if ($reported === $client || (is_string($reported) && $client instanceof $reported)) {
                return null;
            }
        }

        $span = $this->tracer
            ->spanBuilder($operation->name())
            ->setParent($parent)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute(DbAttributes::DB_SYSTEM_NAME, DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_REDIS)
            ->setAttributes($this->operationAttributes($operation))
            ->setAttributes(self::endpointAttributes($endpoint))
            ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, $function)
            ->setAttribute(CodeAttributes::CODE_FILE_PATH, $filename)
            ->setAttribute(CodeAttributes::CODE_LINE_NUMBER, $lineno)
            ->startSpan();

        return Context::storage()->attach($span->storeInContext($parent)->with(self::reporting(), [...$reporting, $client, ...$sendsThrough]));
    }

    /**
     * Describes a span that has started with the operation it turned out to be. For a client that
     * only knows what it sends once it has sent it: a transaction given as a callback queues its
     * commands while it runs.
     *
     * The span is renamed. A sampler has only seen what {@see self::start()} was given.
     */
    public function describe(?ContextStorageScopeInterface $scope, Operation $operation): void
    {
        if ($scope === null) {
            return;
        }

        Span::fromContext($scope->context())
            ->updateName($operation->name())
            ->setAttributes($this->operationAttributes($operation));
    }

    /**
     * @return array<non-empty-string, string|int|null>
     */
    private function operationAttributes(Operation $operation): array
    {
        return [
            DbAttributes::DB_OPERATION_NAME => $operation->name(),
            DbAttributes::DB_OPERATION_BATCH_SIZE => $operation->batchSize(),
            DbAttributes::DB_STORED_PROCEDURE_NAME => $operation->storedProcedureName(),
            DbAttributes::DB_QUERY_TEXT => $this->configuration->captureQueryText ? $operation->queryText() : null,
        ];
    }

    /**
     * @return array<non-empty-string, string|int|null>
     */
    private static function endpointAttributes(?Endpoint $endpoint): array
    {
        $address = $endpoint?->address;
        $port = $endpoint?->port;

        return [
            DbAttributes::DB_NAMESPACE => $endpoint?->database,
            ServerAttributes::SERVER_ADDRESS => $address,
            // The conventions ask for the port only when it is not the default one.
            ServerAttributes::SERVER_PORT => $address !== null && $port !== self::DEFAULT_PORT ? $port : null,
        ];
    }

    /**
     * Whether the span of a scope that {@see self::start()} returned is recorded. When it is not,
     * an instrumentation need not read from the client what it would only pass to {@see self::end()}.
     */
    public function isRecording(?ContextStorageScopeInterface $scope): bool
    {
        return $scope !== null && Span::fromContext($scope->context())->isRecording();
    }

    /**
     * The clients whose calls are part of the operations being reported in a context.
     *
     * @return ContextKeyInterface<list<object|class-string>>
     */
    private static function reporting(): ContextKeyInterface
    {
        /** @var ContextKeyInterface<list<object|class-string>>|null $key */
        static $key = null;

        return $key ??= Context::createKey('opentelemetry-auto-redis-reporting');
    }

    /**
     * Ends the span that {@see self::start()} started. Does nothing for the null that start()
     * returns when it started none.
     *
     * @param Throwable|null $exception the exception the client threw, if it threw one
     * @param string|null $error the error Redis replied with, such as `WRONGTYPE Operation against a key ...`,
     *        for a client that reports it without throwing
     * @param Endpoint|null $endpoint the server, when it was not known to {@see self::start()}: a client
     *        that connects when it sends its first command only knows its server afterwards
     */
    public function end(
        ?ContextStorageScopeInterface $scope,
        ?Throwable $exception = null,
        ?string $error = null,
        ?Endpoint $endpoint = null,
    ): void {
        if ($scope === null) {
            return;
        }

        $scope->detach();
        $span = Span::fromContext($scope->context());

        if ($endpoint !== null) {
            $span->setAttributes(self::endpointAttributes($endpoint));
        }

        $error ??= $exception?->getMessage();
        if ($exception !== null || $error !== null) {
            // Redis starts an error reply with a prefix in upper case, which is its status code.
            $word = $error === null ? '' : explode(' ', $error, 2)[0];
            $prefix = preg_match('/^[A-Z][A-Z0-9_]*$/', $word) === 1 ? $word : null;

            if ($exception !== null) {
                self::recordException($span, $exception);
            }
            $span->setAttribute(DbAttributes::DB_RESPONSE_STATUS_CODE, $prefix);
            $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception !== null ? $exception::class : ($prefix ?? ErrorAttributes::ERROR_TYPE_VALUE_OTHER));
            $span->setStatus(StatusCode::STATUS_ERROR, self::withoutQuotedInput($error ?? ''));
        }

        $span->end();
    }

    /**
     * A client that throws for an error reply puts the reply in the message of its exception, with
     * the input Redis quotes. Such an exception is recorded without that input, and without its
     * stack trace, which starts with the message: where the command was called is on the span.
     */
    private static function recordException(SpanInterface $span, Throwable $exception): void
    {
        $message = $exception->getMessage();
        $withoutInput = self::withoutQuotedInput($message);
        if ($withoutInput === $message) {
            $span->recordException($exception);

            return;
        }

        $span->addEvent('exception', [
            ExceptionAttributes::EXCEPTION_TYPE => $exception::class,
            ExceptionAttributes::EXCEPTION_MESSAGE => $withoutInput,
        ]);
    }

    /**
     * Redis quotes the input it rejects, as in "unknown command 'x'", and that input can be a
     * value. The input can itself contain a quote, so one quote does not show where it ends:
     * everything from the first quote of the message to the last is replaced.
     */
    private static function withoutQuotedInput(string $error): string
    {
        return preg_replace('/[\'`].*[\'`]/s', "'?'", $error) ?? '';
    }
}
