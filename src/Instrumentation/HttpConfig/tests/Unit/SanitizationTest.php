<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\HttpConfig\Unit;

use League\Uri\Http;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\ConfigurationRegistry;
use OpenTelemetry\API\Instrumentation\Configuration\General\SanitizationConfig;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\HttpConfig;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\Sanitization;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer\DefaultSanitizer;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer\MultiSanitizer;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UriSanitizer\RedactSensitiveQueryStringValuesSanitizer;
use OpenTelemetry\Contrib\Instrumentation\HttpConfig\UrlSanitization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SanitizationTest extends TestCase
{
    private const URL = 'https://user:pass@example.com?sig=abc&token=def&Token=ghi&key=value';

    /**
     * @see https://github.com/open-telemetry/opentelemetry-configuration/blob/v1.0.0/schema/instrumentation.yaml
     */
    #[DataProvider('configProvider')]
    public function testReadsTheGeneralConfiguration(array $config, ?array $expected): void
    {
        $sanitization = Sanitization::fromConfig(new SanitizationConfig($config));

        $this->assertSame($expected, $sanitization->url->sensitiveQueryParameters);
        $this->assertSame($expected !== null, $sanitization->url->isConfigured());
    }

    public static function configProvider(): iterable
    {
        yield 'a list' => [['url' => ['sensitive_query_parameters' => ['token', 'sig']]], ['token', 'sig']];
        yield 'an empty list' => [['url' => ['sensitive_query_parameters' => []]], []];
        yield 'a null list' => [['url' => ['sensitive_query_parameters' => null]], null];
        yield 'no list' => [['url' => []], null];
        yield 'no url' => [[], null];
    }

    public function testIsUnsetWhenTheConfigurationHasNoSanitization(): void
    {
        $sanitization = Sanitization::fromConfigProperties(new ConfigurationRegistry());

        $this->assertFalse($sanitization->url->isConfigured());
        $this->assertSame(UrlSanitization::DEFAULT_SENSITIVE_QUERY_PARAMETERS, $sanitization->url->redactedQueryParameters());
    }

    public function testAConfiguredListReplacesTheDefaultList(): void
    {
        $config = HttpConfig::fromConfigProperties(self::configuration(['token']));

        // `sig` is in the default list, and names are case-sensitive.
        $this->assertSame(
            'https://REDACTED:REDACTED@example.com?sig=abc&token=REDACTED&Token=ghi&key=value',
            (string) $config->sanitizer->sanitize(Http::new(self::URL)),
        );
    }

    public function testAnEmptyListDisablesTheRedactionOfQueryParameters(): void
    {
        $config = HttpConfig::fromConfigProperties(self::configuration([]));

        $this->assertSame(
            'https://REDACTED:REDACTED@example.com?sig=abc&token=def&Token=ghi&key=value',
            (string) $config->sanitizer->sanitize(Http::new(self::URL)),
        );
    }

    public function testTheDefaultListAppliesWhenNothingIsConfigured(): void
    {
        $config = HttpConfig::fromConfigProperties(new ConfigurationRegistry());

        $this->assertEquals(new HttpConfig(), $config);
        $this->assertSame(
            'https://REDACTED:REDACTED@example.com?sig=REDACTED&token=def&Token=ghi&key=value',
            (string) $config->sanitizer->sanitize(Http::new(self::URL)),
        );
    }

    public function testTheDefaultListIsThatOfTheUrlSemanticConventions(): void
    {
        $query = 'X-Amz-Signature=a&X-Amz-Credential=b&X-Amz-Security-Token=c&AWSAccessKeyId=d&Signature=e&sig=f&X-Goog-Signature=g';

        $this->assertSame(
            'https://example.com?X-Amz-Signature=REDACTED&X-Amz-Credential=REDACTED&X-Amz-Security-Token=REDACTED&AWSAccessKeyId=REDACTED&Signature=REDACTED&sig=REDACTED&X-Goog-Signature=REDACTED&key=value',
            (string) (new HttpConfig())->sanitizer->sanitize(Http::new('https://example.com?' . $query . '&key=value')),
        );
    }

    public function testTheListAppliesToTheDefaultSanitizerAmongOthers(): void
    {
        $http = new HttpConfig(
            sanitizer: MultiSanitizer::composite([
                new DefaultSanitizer(),
                new RedactSensitiveQueryStringValuesSanitizer(['key']),
            ]),
            knownHttpMethods: ['GET'],
        );

        $config = HttpConfig::fromConfigProperties(self::configuration(['token'], $http));

        $this->assertSame(['GET'], $config->knownHttpMethods);
        $this->assertSame(
            'https://REDACTED:REDACTED@example.com?sig=abc&token=REDACTED&Token=ghi&key=REDACTED',
            (string) $config->sanitizer->sanitize(Http::new(self::URL)),
        );
    }

    public function testSanitizersThatDoNotFollowTheOptionsAreLeftAlone(): void
    {
        $sanitizer = new RedactSensitiveQueryStringValuesSanitizer(['key']);
        $http = new HttpConfig(sanitizer: $sanitizer);

        $config = HttpConfig::fromConfigProperties(self::configuration(['token'], $http));

        $this->assertSame($http, $config);
        $this->assertSame($sanitizer, $config->sanitizer);
    }

    public function testNothingChangesWhenTheListIsTheOneInUse(): void
    {
        $http = new HttpConfig();

        $this->assertSame($http, $http->withSanitization(new Sanitization(
            new UrlSanitization(UrlSanitization::DEFAULT_SENSITIVE_QUERY_PARAMETERS),
        )));
    }

    /**
     * @param list<string> $sensitiveQueryParameters
     */
    private static function configuration(array $sensitiveQueryParameters, ?HttpConfig $http = null): ConfigurationRegistry
    {
        $registry = new ConfigurationRegistry();
        $registry->add(new SanitizationConfig(['url' => ['sensitive_query_parameters' => $sensitiveQueryParameters]]));
        if ($http !== null) {
            $registry->add($http);
        }

        return $registry;
    }
}
