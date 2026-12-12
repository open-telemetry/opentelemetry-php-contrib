<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;

/**
 * The configuration an instrumentation is registered with: this package's, or none.
 */
final class Configuration implements ConfigProperties
{
    public function __construct(private readonly ?RedisConfiguration $configuration = new RedisConfiguration())
    {
    }

    #[\Override]
    public function get(string $id): mixed
    {
        return $id === RedisConfiguration::class ? $this->configuration : null;
    }
}
