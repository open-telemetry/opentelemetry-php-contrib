<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Laravel;

use OpenTelemetry\SemConv\Attributes\HttpAttributes;

/**
 * Reports HTTP methods as the HTTP semantic conventions require. Not part of the public API.
 */
final class HttpMethod
{
    private const KNOWN = [
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_CONNECT,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_DELETE,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_GET,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_HEAD,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OPTIONS,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_PATCH,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_POST,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_PUT,
        HttpAttributes::HTTP_REQUEST_METHOD_VALUE_TRACE,
        'QUERY',
    ];

    /**
     * Returns the method in upper case when it is a known one, and `_OTHER` when it is not.
     */
    public static function normalize(string $method): string
    {
        $upper = strtoupper($method);

        return in_array($upper, self::KNOWN, true) ? $upper : HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER;
    }

    /**
     * Returns the method as sent when `http.request.method` does not carry it unchanged, and null when it does.
     */
    public static function original(string $method): ?string
    {
        return self::normalize($method) === $method ? null : $method;
    }

    /**
     * Returns the method for a span name, which is `HTTP` for a method that is not known.
     */
    public static function forSpanName(string $method): string
    {
        $normalized = self::normalize($method);

        return $normalized === HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER ? 'HTTP' : $normalized;
    }
}
