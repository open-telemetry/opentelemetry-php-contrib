<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis\Hooks;

use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisTracer;

/**
 * Instruments one Redis client.
 *
 * Implementations are loaded through SPI. To cover a client this package does not, implement this
 * interface and register the class for it with `ServiceLoader::register(Hook::class, ...)`. Report
 * every operation through the {@see RedisTracer}, so that the client's telemetry matches the others'.
 *
 * {@see RedisTracer::start()} returns null when a client built on this one is already reporting the
 * operation. Then there is nothing to end.
 */
interface Hook
{
    public function instrument(
        RedisConfiguration $configuration,
        HookManagerInterface $hookManager,
        RedisTracer $tracer,
    ): void;
}
