<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use Nevay\SPI\ServiceLoader;
use Nevay\SPI\ServiceProviderDependency\ExtensionDependency;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Instrumentation;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Hooks\Hook;
use OpenTelemetry\SemConv\Version;

#[ExtensionDependency('opentelemetry', '^1.0')]
final class RedisInstrumentation implements Instrumentation
{
    public const NAME = 'io.opentelemetry.contrib.php.redis';

    /** @psalm-suppress PossiblyUnusedMethod */
    #[\Override]
    public function register(HookManagerInterface $hookManager, ConfigProperties $configuration, Context $context): void
    {
        $config = $configuration->get(RedisConfiguration::class) ?? new RedisConfiguration();
        if (!$config instanceof RedisConfiguration || !$config->enabled) {
            return;
        }

        $tracer = new RedisTracer(
            $context->tracerProvider->getTracer(self::NAME, schemaUrl: Version::VERSION_1_45_0->url()),
            $config,
        );

        foreach (ServiceLoader::load(Hook::class) as $hook) {
            /** @var Hook $hook */
            $hook->instrument($config, $hookManager, $tracer);
        }
    }
}
