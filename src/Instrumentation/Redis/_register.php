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
use OpenTelemetry\Contrib\Instrumentation\Redis\Hooks;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisInstrumentation;

ServiceLoader::register(Instrumentation::class, RedisInstrumentation::class);
ServiceLoader::register(ComponentProvider::class, Configuration\Config\InstrumentationConfigurationRedis::class);
ServiceLoader::register(EnvComponentLoader::class, Configuration\ConfigEnv\InstrumentationConfigurationRedis::class);

// One hook per Redis client. A package can add a client by registering its own Hooks\Hook.
ServiceLoader::register(Hooks\Hook::class, Hooks\PhpRedis::class);
ServiceLoader::register(Hooks\Hook::class, Hooks\Predis::class);
ServiceLoader::register(Hooks\Hook::class, Hooks\Relay::class);
