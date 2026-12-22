<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\HttpConfig;

/**
 * A sanitizer whose behaviour follows the general URL sanitization options.
 *
 * {@see HttpConfig::withSanitization()} passes the options to the sanitizers that implement this,
 * and leaves the others as they are.
 */
interface UrlSanitizationAware extends UriSanitizer
{
    /**
     * Returns a sanitizer that follows the given options. It may be this instance when nothing
     * changes.
     */
    public function withUrlSanitization(UrlSanitization $urlSanitization): UriSanitizer;
}
