<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

use Redis;

/**
 * A client of an application's own, which does something of its own around a command. The hooks
 * of a method run for a method that overrides it too, so they run twice for one command here.
 */
final class RedisThatOverridesSet extends Redis
{
    /** @psalm-suppress MethodSignatureMismatch,ImplementedReturnTypeMismatch The signature is that of phpredis 6, which Psalm's stub is not. */
    #[\Override]
    public function set(string $key, mixed $value, mixed $options = null): Redis|string|bool
    {
        return parent::set($key, $value, $options);
    }
}
