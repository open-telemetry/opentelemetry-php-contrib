<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Logs\Monolog;

use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;

/**
 * The configuration of a {@see Handler} that is not given one.
 *
 * A handler is made by the application, not by the SDK, so nothing hands it the configuration
 * the SDK loaded. The SDK autoloader gives that configuration to each instrumentation it
 * registers, so this is registered as one, to keep it for the handlers. It hooks nothing.
 */
final class DefaultHandlerConfiguration implements Instrumentation
{
    private static ?HandlerConfiguration $configuration = null;

    public function register(HookManagerInterface $hookManager, ConfigProperties $configuration, Context $context): void
    {
        self::$configuration = $configuration->get(HandlerConfiguration::class);
    }

    /**
     * What the SDK autoloader loaded, and the defaults when it has not run or loaded nothing.
     */
    public static function get(): HandlerConfiguration
    {
        return self::$configuration ?? new HandlerConfiguration();
    }
}
