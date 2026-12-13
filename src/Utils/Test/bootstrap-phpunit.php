<?php

/**
 * This file is loaded by PHPUnit (per phpunit bootstrap configuration).
 * Any OTEL_* env vars can be set in phpunit.xml.dist before this point,
 * so we can re-trigger autoloading the SDK.
 *
 * With PHPUnit 10 or later, {@see \OpenTelemetry\TestUtils\PHPUnit\Extension} does the same and
 * also empties the in-memory storage after each test.
 */

declare(strict_types=1);

\OpenTelemetry\TestUtils\InMemorySdk::boot();
