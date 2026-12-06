<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\ConfigEnv;

use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoader;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoaderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use Override;

/**
 * @implements EnvComponentLoader<InstrumentationConfiguration>
 */
final class InstrumentationConfigurationRedis implements EnvComponentLoader
{
    #[Override]
    public function load(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): InstrumentationConfiguration
    {
        $disabledInstrumentations = $env->list('OTEL_PHP_DISABLED_INSTRUMENTATIONS') ?? [];

        return new RedisConfiguration(
            enabled: !in_array('all', $disabledInstrumentations, true) && !in_array('redis', $disabledInstrumentations, true),
            captureQueryText: $env->bool('OTEL_PHP_INSTRUMENTATION_REDIS_CAPTURE_QUERY_TEXT') ?? true,
        );
    }

    #[Override]
    public function name(): string
    {
        return RedisConfiguration::class;
    }
}
