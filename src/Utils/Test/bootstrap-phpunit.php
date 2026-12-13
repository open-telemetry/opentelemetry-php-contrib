<?php

/**
 * This file is loaded by PHPUnit (per phpunit bootstrap configuration).
 * It re-triggers autoloading the SDK, so OTEL_* env vars can be set in phpunit.xml.dist
 * before this point. The exception is the variables of
 * {@see \OpenTelemetry\TestUtils\InMemorySdk::ENVIRONMENT}, which are always replaced.
 *
 * With PHPUnit 10 or later, {@see \OpenTelemetry\TestUtils\PHPUnit\Extension} does the same and
 * also empties the in-memory storage after each test.
 */

declare(strict_types=1);

\OpenTelemetry\TestUtils\InMemorySdk::boot();
