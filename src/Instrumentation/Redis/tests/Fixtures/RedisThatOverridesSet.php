<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

use Redis;

/**
 * A client of an application's own, which keeps a copy of what it sets. The hooks of a method run
 * for a method that overrides it too, so they run three times here, for two commands.
 */
final class RedisThatOverridesSet extends Redis
{
    /** @psalm-suppress MethodSignatureMismatch,ImplementedReturnTypeMismatch The signature is that of phpredis 6, which Psalm's stub is not. */
    #[\Override]
    public function set(string $key, mixed $value, mixed $options = null): Redis|string|bool
    {
        parent::set($key . ':copy', $value, $options);

        return parent::set($key, $value, $options);
    }
}
