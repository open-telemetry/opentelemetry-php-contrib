<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Wordpress\Configuration\ConfigEnv;

use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoader;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoaderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Wordpress\Configuration\WordpressConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Wordpress\WordpressInstrumentation;
use Override;

/**
 * @implements EnvComponentLoader<InstrumentationConfiguration>
 */
final class InstrumentationConfigurationWordpress implements EnvComponentLoader
{
    #[Override]
    public function load(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): InstrumentationConfiguration
    {
        $disabledInstrumentations = $env->list('OTEL_PHP_DISABLED_INSTRUMENTATIONS') ?? [];

        return new WordpressConfiguration(
            enabled: !in_array('all', $disabledInstrumentations, true) && !in_array(WordpressInstrumentation::NAME, $disabledInstrumentations, true),
        );
    }

    #[Override]
    public function name(): string
    {
        return WordpressConfiguration::class;
    }
}
