<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\ConfigEnv;

use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoader;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoaderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\PDOConfiguration;
use Override;

/**
 * @implements EnvComponentLoader<InstrumentationConfiguration>
 */
final class InstrumentationConfigurationPDO implements EnvComponentLoader
{
    #[Override]
    public function load(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): InstrumentationConfiguration
    {
        $disabledInstrumentations = $env->list('OTEL_PHP_DISABLED_INSTRUMENTATIONS') ?? [];

        return new PDOConfiguration(
            enabled: !in_array('all', $disabledInstrumentations, true) && !in_array('pdo', $disabledInstrumentations, true),
            distributeStatementToLinkedSpans: $env->bool('OTEL_PHP_INSTRUMENTATION_PDO_DISTRIBUTE_STATEMENT_TO_LINKED_SPANS')
                // The name this setting has had in php.ini.
                ?? filter_var(get_cfg_var('otel.instrumentation.pdo.distribute_statement_to_linked_spans'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                ?? false,
        );
    }

    #[Override]
    public function name(): string
    {
        return PDOConfiguration::class;
    }
}
