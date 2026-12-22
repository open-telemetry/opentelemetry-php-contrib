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
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration;
use OpenTelemetry\Contrib\Instrumentation\Redis\PhpRedisInstrumentation;
use OpenTelemetry\Contrib\Instrumentation\Redis\PredisInstrumentation;
use OpenTelemetry\Contrib\Instrumentation\Redis\RelayInstrumentation;

// One instrumentation per Redis client. SPI loads each when its client is installed.
ServiceLoader::register(Instrumentation::class, PhpRedisInstrumentation::class);
ServiceLoader::register(Instrumentation::class, PredisInstrumentation::class);
ServiceLoader::register(Instrumentation::class, RelayInstrumentation::class);
ServiceLoader::register(ComponentProvider::class, Configuration\Config\InstrumentationConfigurationRedis::class);
ServiceLoader::register(EnvComponentLoader::class, Configuration\ConfigEnv\InstrumentationConfigurationRedis::class);
