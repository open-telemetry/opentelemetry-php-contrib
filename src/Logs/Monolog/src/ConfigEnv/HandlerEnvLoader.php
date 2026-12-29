<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Logs\Monolog\ConfigEnv;

use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoader;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoaderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Logs\Monolog\Handler;
use OpenTelemetry\Contrib\Logs\Monolog\HandlerConfiguration;

/**
 * @implements EnvComponentLoader<InstrumentationConfiguration>
 */
final class HandlerEnvLoader implements EnvComponentLoader
{
    public const OTEL_PHP_MONOLOG_ATTRIB_MODE = 'OTEL_PHP_MONOLOG_ATTRIB_MODE';

    /**
     * The SDK looks its loaders up by the type this method declares, and asks for those of
     * InstrumentationConfiguration. A narrower type here means this is never called.
     */
    public function load(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): InstrumentationConfiguration
    {
        return new HandlerConfiguration(
            mode: $env->enum(self::OTEL_PHP_MONOLOG_ATTRIB_MODE, Handler::MODES) ?? Handler::DEFAULT_MODE,
        );
    }

    public function name(): string
    {
        return HandlerConfiguration::class;
    }
}
