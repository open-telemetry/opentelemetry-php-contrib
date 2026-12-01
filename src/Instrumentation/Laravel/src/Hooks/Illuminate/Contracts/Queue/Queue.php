<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Illuminate\Contracts\Queue;

use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context as InstrumentationContext;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Hook;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Illuminate\Queue\AttributesBuilder;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\PostHookTrait;
use OpenTelemetry\Contrib\Instrumentation\Laravel\LaravelConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Laravel\LaravelInstrumentation;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\MessagingIncubatingAttributes;
use OpenTelemetry\SemConv\Version;
use Throwable;

/** @psalm-suppress UnusedClass */
class Queue implements Hook
{
    use AttributesBuilder;
    use PostHookTrait;

    #[\Override]
    public function instrument(
        LaravelConfiguration $configuration,
        HookManagerInterface $hookManager,
        InstrumentationContext $context,
    ): void {
        $tracer = $context->tracerProvider->getTracer(
            LaravelInstrumentation::buildProviderName('queue'),
            schemaUrl: Version::VERSION_1_45_0->url(),
        );

        $this->hookBulk($hookManager, $tracer);
        $this->hookLater($hookManager, $tracer);
        $this->hookPushRaw($hookManager, $tracer);
    }

    /** @psalm-suppress ArgumentTypeCoercion,PossiblyUnusedReturnValue  */
    protected function hookBulk(HookManagerInterface $hookManager, TracerInterface $tracer): void
    {
        $hookManager->hook(
            QueueContract::class,
            'bulk',
            preHook: function (QueueContract $queue, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer) {
                $attributes = array_merge([
                    CodeAttributes::CODE_FUNCTION_NAME => sprintf('%s::%s', $class, $function),
                    CodeAttributes::CODE_FILE_PATH => $filename,
                    CodeAttributes::CODE_LINE_NUMBER => $lineno,
                    MessagingIncubatingAttributes::MESSAGING_BATCH_MESSAGE_COUNT => count($params[0] ?? []),
                ], $this->operationAttributes(MessagingIncubatingAttributes::MESSAGING_OPERATION_TYPE_VALUE_SEND), $this->contextualMessageSystemAttributes($queue, [], $params[2] ?? null));

                /** @psalm-suppress ArgumentTypeCoercion */
                $span = $tracer
                    ->spanBuilder(vsprintf('%s %s', [
                        MessagingIncubatingAttributes::MESSAGING_OPERATION_TYPE_VALUE_SEND,
                        /** @phan-suppress-next-line PhanUndeclaredMethod */
                        method_exists($queue, 'getQueue') ? $queue->getQueue($params[2] ?? null) : $queue->getConnectionName(),
                    ]))
                    ->setSpanKind(SpanKind::KIND_PRODUCER)
                    ->setAttributes($attributes)
                    ->startSpan();

                Context::storage()->attach($span->storeInContext(Context::getCurrent()));

                return $params;
            },
            postHook: function (QueueContract $queue, array $params, $returnValue, ?Throwable $exception) {
                $this->endSpan($exception);
            },
        );
    }

    /** @psalm-suppress ArgumentTypeCoercion,PossiblyUnusedReturnValue  */
    protected function hookLater(HookManagerInterface $hookManager, TracerInterface $tracer): void
    {
        $hookManager->hook(
            QueueContract::class,
            'later',
            preHook: function (QueueContract $queue, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($tracer) {
                $estimateDeliveryTimestamp = match (true) {
                    is_int($params[0]) => (new \DateTimeImmutable())->add(new DateInterval("PT{$params[0]}S"))->getTimestamp(),
                    $params[0] instanceof DateInterval => (new \DateTimeImmutable())->add($params[0])->getTimestamp(),
                    $params[0] instanceof DateTimeInterface => ($params[0])->getTimestamp(),
                    default => $params[0],
                };

                $attributes = array_merge([
                    CodeAttributes::CODE_FUNCTION_NAME => sprintf('%s::%s', $class, $function),
                    CodeAttributes::CODE_FILE_PATH => $filename,
                    CodeAttributes::CODE_LINE_NUMBER => $lineno,
                    'messaging.message.delivery_timestamp' => $estimateDeliveryTimestamp,
                ], $this->operationAttributes(MessagingIncubatingAttributes::MESSAGING_OPERATION_TYPE_VALUE_CREATE), $this->contextualMessageSystemAttributes($queue, [], $params[3] ?? null));

                /** @psalm-suppress ArgumentTypeCoercion */
                $span = $tracer
                    ->spanBuilder(vsprintf('%s %s', [
                        MessagingIncubatingAttributes::MESSAGING_OPERATION_TYPE_VALUE_CREATE,
                        /** @phan-suppress-next-line PhanUndeclaredMethod */
                        method_exists($queue, 'getQueue') ? $queue->getQueue($params[3] ?? null) : $queue->getConnectionName(),
                    ]))
                    ->setSpanKind(SpanKind::KIND_PRODUCER)
                    ->setAttributes($attributes)
                    ->startSpan();

                Context::storage()->attach($span->storeInContext(Context::getCurrent()));

                return $params;
            },
            postHook: function (QueueContract $queue, array $params, $returnValue, ?Throwable $exception) {
                $this->endSpan($exception);
            },
        );
    }

    /** @psalm-suppress ArgumentTypeCoercion,PossiblyUnusedReturnValue  */
    protected function hookPushRaw(HookManagerInterface $hookManager, TracerInterface $tracer): void
    {
        $hookManager->hook(
            QueueContract::class,
            'pushRaw',
            preHook: function (QueueContract $queue, array $params, string $_class, string $_function, ?string $_filename, ?int $_lineno) use ($tracer) {
                $attributes = array_merge(
                    /** @phan-suppress-next-line PhanParamTooFewUnpack */
                    $this->buildMessageAttributes($queue, ...$params),
                    $this->operationAttributes(MessagingIncubatingAttributes::MESSAGING_OPERATION_TYPE_VALUE_CREATE),
                );

                $parent = Context::getCurrent();
                /** @psalm-suppress ArgumentTypeCoercion */
                $span = $tracer
                    ->spanBuilder(vsprintf('%s %s', [
                        MessagingIncubatingAttributes::MESSAGING_OPERATION_TYPE_VALUE_CREATE,
                        $attributes[MessagingIncubatingAttributes::MESSAGING_DESTINATION_NAME],
                    ]))
                    ->setSpanKind(SpanKind::KIND_PRODUCER)
                    ->setAttributes($attributes)
                    ->startSpan();

                Context::storage()->attach($span->storeInContext($parent));

                return $params;
            },
            postHook: function (QueueContract $queue, array $params, $returnValue, ?Throwable $exception) {
                $this->endSpan($exception);
            },
        );
    }
}
