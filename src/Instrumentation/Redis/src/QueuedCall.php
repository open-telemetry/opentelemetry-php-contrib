<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

/**
 * A call that asks the client to queue a command, after `multi()` or `pipeline()`. The command
 * joins the batch when the call ends, if the client did queue it.
 *
 * @internal
 */
final class QueuedCall
{
    /**
     * @param array<array-key, mixed> $arguments
     * @param string $class the class whose method was called: the client's, or a subclass that overrides it
     */
    public function __construct(
        public readonly string $name,
        public readonly array $arguments,
        public readonly string $class,
    ) {
    }
}
