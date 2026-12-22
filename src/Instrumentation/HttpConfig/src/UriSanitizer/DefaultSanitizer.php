<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer;

use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UrlSanitization;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UrlSanitizationAware;
use Override;
use Psr\Http\Message\UriInterface;

/**
 * Applies default sanitization as specified by semantic conventions: redacts the user info, and the
 * values of the sensitive query parameters. The general URL sanitization options replace the list of
 * those parameters.
 *
 * @see https://opentelemetry.io/docs/specs/semconv/registry/attributes/url/#url-full
 */
final class DefaultSanitizer implements UrlSanitizationAware
{

    private readonly UriSanitizer $sanitizer;

    public function __construct(
        private readonly UrlSanitization $urlSanitization = new UrlSanitization(),
    ) {
        $sanitizers = [new RedactUsernamePasswordSanitizer()];
        if ($parameters = $urlSanitization->redactedQueryParameters()) {
            $sanitizers[] = new RedactSensitiveQueryStringValuesSanitizer($parameters);
        }

        $this->sanitizer = MultiSanitizer::composite($sanitizers);
    }

    #[Override]
    public function withUrlSanitization(UrlSanitization $urlSanitization): UriSanitizer
    {
        return $urlSanitization->redactedQueryParameters() === $this->urlSanitization->redactedQueryParameters()
            ? $this
            : new self($urlSanitization);
    }

    #[Override]
    public function sanitize(UriInterface $uri): UriInterface
    {
        return $this->sanitizer->sanitize($uri);
    }
}
