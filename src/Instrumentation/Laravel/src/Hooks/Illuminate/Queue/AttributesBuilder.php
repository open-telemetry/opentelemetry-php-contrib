<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Illuminate\Queue;

use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\BeanstalkdQueue;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\SqsQueue;
use OpenTelemetry\SemConv\Incubating\Attributes\MessagingIncubatingAttributes;

trait AttributesBuilder
{
    private function buildMessageAttributes(
        QueueContract $queue,
        string $rawPayload,
        ?string $queueName = null,
        array $options = [],
        mixed ...$params,
    ): array {
        $payload = json_decode($rawPayload, true) ?? [];

        return array_merge([
            MessagingIncubatingAttributes::MESSAGING_DESTINATION_NAME => '(anonymous)',
            MessagingIncubatingAttributes::MESSAGING_MESSAGE_ID => $payload['uuid'] ?? $payload['id'] ?? null,
            MessagingIncubatingAttributes::MESSAGING_MESSAGE_ENVELOPE_SIZE => strlen($rawPayload),
            'messaging.message.job_name' => $payload['displayName'] ?? $payload['job'] ?? null,
            'messaging.message.attempts' => $payload['attempts'] ?? 0,
            'messaging.message.max_exceptions' => $payload['maxExceptions'] ?? null,
            'messaging.message.max_tries' => $payload['maxTries'] ?? null,
            'messaging.message.retry_until' => $payload['retryUntil'] ?? null,
            'messaging.message.timeout' => $payload['timeout'] ?? null,
        ], $this->contextualMessageSystemAttributes($queue, $payload, $queueName, $options, ...$params));
    }

    /**
     * The operation, which every messaging span has to name. Laravel's queues have no operation names of their own,
     * so the name is the type.
     *
     * @return array<non-empty-string, string>
     */
    private function operationAttributes(string $type): array
    {
        return [
            MessagingIncubatingAttributes::MESSAGING_OPERATION_NAME => $type,
            MessagingIncubatingAttributes::MESSAGING_OPERATION_TYPE => $type,
        ];
    }

    private function contextualMessageSystemAttributes(
        QueueContract $queue,
        array $payload,
        ?string $queueName = null,
        array $options = [],
        mixed ...$params,
    ): array {
        return match (true) {
            $queue instanceof BeanstalkdQueue => $this->beanstalkContextualAttributes($queue, $payload, $queueName, $options, ...$params),
            $queue instanceof RedisQueue => $this->redisContextualAttributes($queue, $payload, $queueName, $options, ...$params),
            $queue instanceof SqsQueue => $this->awsSqsContextualAttributes($queue, $payload, $queueName, $options, ...$params),
            $queue instanceof DatabaseQueue => [MessagingIncubatingAttributes::MESSAGING_DESTINATION_NAME => $queue->getQueue($queueName)],
            default => [],
        };
    }

    private function beanstalkContextualAttributes(BeanstalkdQueue $queue, array $_payload, ?string $queueName = null, array $_options = [], mixed ...$_params): array
    {
        return [
            MessagingIncubatingAttributes::MESSAGING_SYSTEM_NAME => 'beanstalk',
            MessagingIncubatingAttributes::MESSAGING_DESTINATION_NAME => $queue->getQueue($queueName),
        ];
    }

    private function redisContextualAttributes(RedisQueue $queue, array $_payload, ?string $queueName = null, array $_options = [], mixed ...$_params): array
    {
        return [
            MessagingIncubatingAttributes::MESSAGING_SYSTEM_NAME => 'redis',
            MessagingIncubatingAttributes::MESSAGING_DESTINATION_NAME => $queue->getQueue($queueName),
        ];
    }

    private function awsSqsContextualAttributes(SqsQueue $queue, array $_payload, ?string $queueName = null, array $_options = [], mixed ...$_params): array
    {
        return [
            MessagingIncubatingAttributes::MESSAGING_SYSTEM_NAME => MessagingIncubatingAttributes::MESSAGING_SYSTEM_NAME_VALUE_AWS_SQS,
            MessagingIncubatingAttributes::MESSAGING_DESTINATION_NAME => $queue->getQueue($queueName),
        ];
    }
}
