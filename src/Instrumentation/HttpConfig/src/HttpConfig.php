<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\HttpConfig;

use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer\DefaultSanitizer;

final class HttpConfig implements InstrumentationConfiguration
{

    /**
     * @see https://opentelemetry.io/docs/specs/semconv/registry/attributes/http/#http-request-method
     */
    public const HTTP_METHODS = ['CONNECT', 'DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT', 'QUERY', 'TRACE'];

    public function __construct(
        public readonly HttpClientConfig $client = new HttpClientConfig(),
        public readonly HttpServerConfig $server = new HttpServerConfig(),
        public readonly UriSanitizer $sanitizer = new DefaultSanitizer(),
        public readonly array $knownHttpMethods = HttpConfig::HTTP_METHODS,
    ) {
    }

    /**
     * Returns the HTTP configuration an instrumentation should use: the one in the given
     * configuration, or the defaults when it has none, with the general sanitization options
     * applied.
     */
    public static function fromConfigProperties(ConfigProperties $configuration): self
    {
        $config = $configuration->get(self::class);

        return ($config instanceof self ? $config : new self())
            ->withSanitization(Sanitization::fromConfigProperties($configuration));
    }

    /**
     * Applies the general sanitization options to the sanitizers that follow them, which the
     * `default` sanitizer does. Options that are not set change nothing.
     */
    public function withSanitization(Sanitization $sanitization): self
    {
        if (!$sanitization->url->isConfigured() || !$this->sanitizer instanceof UrlSanitizationAware) {
            return $this;
        }

        $sanitizer = $this->sanitizer->withUrlSanitization($sanitization->url);

        return $sanitizer === $this->sanitizer
            ? $this
            : new self($this->client, $this->server, $sanitizer, $this->knownHttpMethods);
    }
}
