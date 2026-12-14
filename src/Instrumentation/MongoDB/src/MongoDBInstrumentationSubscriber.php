<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\MongoDB;

use Closure;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use MongoDB\Driver\Monitoring\SDAMSubscriber;
use MongoDB\Driver\Monitoring\ServerChangedEvent;
use MongoDB\Driver\Monitoring\ServerClosedEvent;
use MongoDB\Driver\Monitoring\ServerHeartbeatFailedEvent;
use MongoDB\Driver\Monitoring\ServerHeartbeatStartedEvent;
use MongoDB\Driver\Monitoring\ServerHeartbeatSucceededEvent;
use MongoDB\Driver\Monitoring\ServerOpeningEvent;
use MongoDB\Driver\Monitoring\TopologyChangedEvent;
use MongoDB\Driver\Monitoring\TopologyClosedEvent;
use MongoDB\Driver\Monitoring\TopologyOpeningEvent;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;
use Throwable;

/**
 * @phan-file-suppress PhanTypeMismatchDeclaredParamNullable
 */
final class MongoDBInstrumentationSubscriber implements CommandSubscriber, SDAMSubscriber
{
    private CachedInstrumentation $instrumentation;
    /**
     * @var Closure(object): string
     */
    private Closure $commandSerializer;
    /**
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $serverAttributes = [];

    /**
     * @param callable(object):string $commandSerializer
     */
    public function __construct(CachedInstrumentation $instrumentation, callable $commandSerializer)
    {
        $this->instrumentation = $instrumentation;
        $this->commandSerializer = static function (object $command) use ($commandSerializer): string {
            try {
                return $commandSerializer($command);
            } catch (Throwable $exception) {
                return '';
            }
        };
    }

    /**
     * @psalm-suppress MixedAssignment,MixedArrayTypeCoercion,MixedArrayOffset,MixedArgument
     * @phan-suppress PhanDeprecatedFunctionInternal,PhanUndeclaredMethod
     */
    public function commandStarted(CommandStartedEvent $event): void
    {
        $command = $event->getCommand();
        $collectionName = MongoDBCollectionExtractor::extract($command);
        $databaseName = $event->getDatabaseName();
        $commandName = $event->getCommandName();

        $version = phpversion('mongodb');
        if ($version !== false && version_compare($version, '1.20.0', '>=')) {
            $host = $event->getHost();
            $port = $event->getPort();
        } else {
            $server = $event->getServer();
            $host = $server->getHost();
            $port = $server->getPort();
        }
        $attributes = $this->serverAttributes[$host][$port] ?? [];

        $isSocket = str_starts_with($host, '/');
        /** @psalm-suppress RiskyTruthyFalsyComparison **/
        $scopedCommand = ($collectionName ? $collectionName . '.' : '') . $commandName;

        $builder = self::startSpan($this->instrumentation, 'MongoDB ' . $scopedCommand)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute(DbAttributes::DB_SYSTEM_NAME, DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_MONGODB)
            ->setAttribute(DbAttributes::DB_NAMESPACE, $databaseName)
            ->setAttribute(DbAttributes::DB_OPERATION_NAME, $commandName)
            ->setAttribute(ServerAttributes::SERVER_ADDRESS, $isSocket ? null : $host)
            ->setAttribute(ServerAttributes::SERVER_PORT, $isSocket ? null : $port)
            ->setAttribute(NetworkAttributes::NETWORK_TRANSPORT, $isSocket ? NetworkAttributes::NETWORK_TRANSPORT_VALUE_UNIX : NetworkAttributes::NETWORK_TRANSPORT_VALUE_TCP)
            ->setAttribute(DbAttributes::DB_QUERY_TEXT, ($this->commandSerializer)($command))
            ->setAttribute(DbAttributes::DB_COLLECTION_NAME, $collectionName)
            ->setAttribute(MongoDBTraceAttributes::DB_MONGODB_REQUEST_ID, $event->getRequestId())
            ->setAttribute(MongoDBTraceAttributes::DB_MONGODB_OPERATION_ID, $event->getOperationId())
            ->setAttributes($attributes)
        ;
        $parent = Context::getCurrent();
        $span = $builder->startSpan();
        Context::storage()->attach($span->storeInContext($parent));
    }

    public function commandSucceeded(CommandSucceededEvent $event): void
    {
        // A write that the server rejects, such as one with a duplicate key, still succeeds as a command:
        // the reply carries the errors, and the driver throws them to the application afterwards.
        self::endSpan(null, self::writeErrorMessage($event->getReply()));
    }

    public function commandFailed(CommandFailedEvent $event): void
    {
        self::endSpan($event->getError());
    }

    private static function writeErrorMessage(object $reply): ?string
    {
        /** @var mixed $writeErrors */
        $writeErrors = $reply->writeErrors ?? null;
        if (is_array($writeErrors) && $writeErrors !== []) {
            /** @var mixed $writeError */
            $writeError = $writeErrors[array_key_first($writeErrors)];

            return self::errorMessage($writeError, 'Write error');
        }

        /** @var mixed $writeConcernError */
        $writeConcernError = $reply->writeConcernError ?? null;
        if ($writeConcernError !== null) {
            return self::errorMessage($writeConcernError, 'Write concern error');
        }

        return null;
    }

    private static function errorMessage(mixed $error, string $fallback): string
    {
        /** @var mixed $message */
        $message = is_object($error) ? $error->errmsg ?? null : null;

        return is_string($message) && $message !== '' ? $message : $fallback;
    }

    /**
     * @param non-empty-string $name
     */
    private static function startSpan(CachedInstrumentation $instrumentation, string $name): SpanBuilderInterface
    {
        return $instrumentation->tracer()
            ->spanBuilder($name);
    }

    private static function endSpan(?Throwable $exception = null, ?string $errorMessage = null): void
    {
        $scope = Context::storage()->scope();
        if ($scope === null) {
            return;
        }

        $scope->detach();
        $span = Span::fromContext($scope->context());
        if ($exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        } elseif ($errorMessage !== null) {
            $span->setStatus(StatusCode::STATUS_ERROR, $errorMessage);
        }

        $span->end();
    }

    /**
     * @todo In a load-balanced scenario, the hello response may be empty.
     */
    public function serverChanged(ServerChangedEvent $event): void
    {
        $host = $event->getHost();
        $port = $event->getPort();
        $info = $event->getNewDescription()->getHelloResponse();
        $attributes = [
            MongoDBTraceAttributes::DB_MONGODB_MASTER => $info['ismaster'] ?? null,
            MongoDBTraceAttributes::DB_MONGODB_READ_ONLY => $info['readOnly'] ?? null,
            MongoDBTraceAttributes::DB_MONGODB_CONNECTION_ID => $info['connectionId'] ?? null,
            MongoDBTraceAttributes::DB_MONGODB_MAX_WIRE_VERSION => $info['maxWireVersion'] ?? null,
            MongoDBTraceAttributes::DB_MONGODB_MIN_WIRE_VERSION => $info['minWireVersion'] ?? null,
            MongoDBTraceAttributes::DB_MONGODB_MAX_BSON_OBJECT_SIZE_BYTES => $info['maxBsonObjectSize'] ?? null,
            MongoDBTraceAttributes::DB_MONGODB_MAX_MESSAGE_SIZE_BYTES => $info['maxMessageSizeBytes'] ?? null,
            MongoDBTraceAttributes::DB_MONGODB_MAX_WRITE_BATCH_SIZE => $info['maxWriteBatchSize'] ?? null,
        ];
        $this->serverAttributes[$host][$port] = $attributes;
    }

    public function serverOpened(ServerOpeningEvent $event): void
    {
    }

    public function serverClosed(ServerClosedEvent $event): void
    {
    }

    public function serverOpening(ServerOpeningEvent $event): void
    {
    }

    public function serverHeartbeatFailed(ServerHeartbeatFailedEvent $event): void
    {
    }

    public function serverHeartbeatStarted(ServerHeartbeatStartedEvent $event): void
    {
    }

    public function serverHeartbeatSucceeded(ServerHeartbeatSucceededEvent $event): void
    {
    }

    public function topologyChanged(TopologyChangedEvent $event): void
    {
    }

    public function topologyClosed(TopologyClosedEvent $event): void
    {
    }

    public function topologyOpening(TopologyOpeningEvent $event): void
    {
    }
}
