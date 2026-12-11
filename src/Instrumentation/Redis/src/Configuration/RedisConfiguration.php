<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis\Configuration;

use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;

final class RedisConfiguration implements InstrumentationConfiguration
{
    /**
     * @param bool $captureQueryText whether spans carry `db.query.text`, the command with its values redacted
     */
    public function __construct(
        public readonly bool $enabled = true,
        public readonly bool $captureQueryText = true,
    ) {
    }
}
