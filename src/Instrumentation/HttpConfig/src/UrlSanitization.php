<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\HttpConfig;

/**
 * The URL sanitization options of declarative configuration: `ExperimentalUrlSanitization`, at
 * `instrumentation/development.general.sanitization.url`.
 *
 * @see https://github.com/open-telemetry/opentelemetry-configuration/blob/v1.0.0/schema/instrumentation.yaml
 */
final class UrlSanitization
{
    /**
     * The query parameters redacted when the configuration names none: the list of the URL semantic
     * conventions, for `url.full` and `url.query`.
     */
    public const DEFAULT_SENSITIVE_QUERY_PARAMETERS = [
        'X-Amz-Signature',
        'X-Amz-Credential',
        'X-Amz-Security-Token',
        'AWSAccessKeyId',
        'Signature',
        'sig',
        'X-Goog-Signature',
    ];

    /**
     * @param list<string>|null $sensitiveQueryParameters The names of the query parameters whose
     *        values are redacted. Names are case-sensitive. The list replaces the default list, it
     *        does not add to it, and an empty list disables the redaction of query parameters.
     *        Null means the option is not set.
     */
    public function __construct(
        public readonly ?array $sensitiveQueryParameters = null,
    ) {
    }

    /**
     * Whether the configuration sets the list, as opposed to leaving the default in place.
     *
     * @psalm-assert-if-true list<string> $this->sensitiveQueryParameters
     */
    public function isConfigured(): bool
    {
        return $this->sensitiveQueryParameters !== null;
    }

    /**
     * The names of the query parameters to redact: the configured list, or the default list when
     * the option is not set.
     *
     * @return list<string>
     */
    public function redactedQueryParameters(): array
    {
        return $this->sensitiveQueryParameters ?? self::DEFAULT_SENSITIVE_QUERY_PARAMETERS;
    }
}
