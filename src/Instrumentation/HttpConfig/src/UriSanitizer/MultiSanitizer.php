<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer;

use function array_key_first;
use function count;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UrlSanitization;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UrlSanitizationAware;
use Override;
use Psr\Http\Message\UriInterface;

final class MultiSanitizer implements UrlSanitizationAware
{

    /**
     * @param array<UriSanitizer> $sanitizers
     */
    private function __construct(
        private readonly array $sanitizers,
    ) {
    }

    /**
     * @param array<UriSanitizer> $sanitizers
     */
    public static function composite(array $sanitizers): UriSanitizer
    {
        return match (count($sanitizers)) {
            0 => new NoopSanitizer(),
            1 => $sanitizers[array_key_first($sanitizers)],
            default => new self($sanitizers),
        };
    }

    #[Override]
    public function withUrlSanitization(UrlSanitization $urlSanitization): UriSanitizer
    {
        $changed = false;
        $sanitizers = [];
        foreach ($this->sanitizers as $sanitizer) {
            $sanitizers[] = $updated = $sanitizer instanceof UrlSanitizationAware
                ? $sanitizer->withUrlSanitization($urlSanitization)
                : $sanitizer;
            $changed = $changed || $updated !== $sanitizer;
        }

        return $changed ? new self($sanitizers) : $this;
    }

    #[Override]
    public function sanitize(UriInterface $uri): UriInterface
    {
        foreach ($this->sanitizers as $sanitizer) {
            $uri = $sanitizer->sanitize($uri);
        }

        return $uri;
    }
}
