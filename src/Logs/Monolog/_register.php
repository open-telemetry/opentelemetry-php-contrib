<?php

/**
 * This file must *only* be used to register SPI components, as it
 * will be pruned automatically via the tbachert/spi plugin.
 */

declare(strict_types=1);

use Nevay\SPI\ServiceLoader;
use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoader;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use OpenTelemetry\Contrib\Logs\Monolog\Config\HandlerComponentProvider;
use OpenTelemetry\Contrib\Logs\Monolog\ConfigEnv\HandlerEnvLoader;
use OpenTelemetry\Contrib\Logs\Monolog\DefaultHandlerConfiguration;

ServiceLoader::register(Instrumentation::class, DefaultHandlerConfiguration::class);
ServiceLoader::register(ComponentProvider::class, HandlerComponentProvider::class);
ServiceLoader::register(EnvComponentLoader::class, HandlerEnvLoader::class);
