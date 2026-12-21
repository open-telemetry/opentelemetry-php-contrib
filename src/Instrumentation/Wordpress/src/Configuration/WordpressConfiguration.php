<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Wordpress\Configuration;

use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;

final class WordpressConfiguration implements InstrumentationConfiguration
{
    public function __construct(
        public readonly bool $enabled = true,
        public readonly bool $captureDbQueryText = false,
    ) {
    }
}
