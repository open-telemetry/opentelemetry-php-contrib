<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\HttpConfig;

use function array_filter;
use function array_values;
use function is_array;
use function is_string;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\Configuration\General\SanitizationConfig;

/**
 * The general sanitization options of declarative configuration: `ExperimentalSanitization`, at
 * `instrumentation/development.general.sanitization`.
 *
 * @see https://github.com/open-telemetry/opentelemetry-configuration/blob/v1.0.0/schema/instrumentation.yaml
 */
final class Sanitization
{
    public function __construct(
        public readonly UrlSanitization $url = new UrlSanitization(),
    ) {
    }

    /**
     * Reads the options from the configuration an instrumentation is registered with. Options the
     * configuration does not set are left unset.
     */
    public static function fromConfigProperties(ConfigProperties $configuration): self
    {
        $config = $configuration->get(SanitizationConfig::class);

        return $config instanceof SanitizationConfig ? self::fromConfig($config) : new self();
    }

    public static function fromConfig(SanitizationConfig $config): self
    {
        $parameters = $config->config['url']['sensitive_query_parameters'] ?? null;

        return new self(new UrlSanitization(
            is_array($parameters) ? array_values(array_filter($parameters, is_string(...))) : null,
        ));
    }
}
