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
use OpenTelemetry\Contrib\Instrumentation\Wordpress\Configuration;
use OpenTelemetry\Contrib\Instrumentation\Wordpress\WordpressInstrumentation;

ServiceLoader::register(Instrumentation::class, WordpressInstrumentation::class);
ServiceLoader::register(ComponentProvider::class, Configuration\Config\InstrumentationConfigurationWordpress::class);
ServiceLoader::register(EnvComponentLoader::class, Configuration\ConfigEnv\InstrumentationConfigurationWordpress::class);
