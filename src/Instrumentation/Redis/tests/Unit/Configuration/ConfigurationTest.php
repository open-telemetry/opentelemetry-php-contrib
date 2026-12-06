<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit\Configuration;

use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoaderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\Config\InstrumentationConfigurationRedis as FileConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\ConfigEnv\InstrumentationConfigurationRedis as EnvConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Processor;

final class ConfigurationTest extends TestCase
{
    #[DataProvider('files')]
    public function test_declarative_configuration(array $yaml, bool $enabled, bool $captureQueryText): void
    {
        $provider = new FileConfiguration();
        $node = $provider->getConfig($this->createStub(ComponentProviderRegistry::class), new NodeBuilder());
        $this->assertSame('redis', $node->getNode(true)->getName());

        /** @var array{enabled?: bool, capture_query_text?: bool} $properties */
        $properties = (new Processor())->process($node->getNode(true), [$yaml]);
        $configuration = $provider->createPlugin($properties, new Context());

        $this->assertInstanceOf(RedisConfiguration::class, $configuration);
        $this->assertSame($enabled, $configuration->enabled);
        $this->assertSame($captureQueryText, $configuration->captureQueryText);
    }

    public static function files(): iterable
    {
        yield 'nothing set' => [[], true, true];
        yield 'disabled' => [['enabled' => false], false, true];
        yield 'without query text' => [['capture_query_text' => false], true, false];
        yield 'everything set' => [['enabled' => true, 'capture_query_text' => true], true, true];
    }

    public function test_declarative_configuration_has_defaults_for_what_is_missing(): void
    {
        $configuration = (new FileConfiguration())->createPlugin([], new Context());

        $this->assertInstanceOf(RedisConfiguration::class, $configuration);
        $this->assertTrue($configuration->enabled);
        $this->assertTrue($configuration->captureQueryText);
    }

    /**
     * @param list<string>|null $disabled
     */
    #[DataProvider('environments')]
    public function test_environment_configuration(?array $disabled, ?bool $capture, bool $enabled, bool $captureQueryText): void
    {
        $env = $this->createStub(EnvResolver::class);
        $env->method('list')->willReturn($disabled);
        $env->method('bool')->willReturn($capture);

        $loader = new EnvConfiguration();
        $configuration = $loader->load($env, $this->createStub(EnvComponentLoaderRegistry::class), new Context());

        $this->assertSame(RedisConfiguration::class, $loader->name());
        $this->assertInstanceOf(RedisConfiguration::class, $configuration);
        $this->assertSame($enabled, $configuration->enabled);
        $this->assertSame($captureQueryText, $configuration->captureQueryText);
    }

    public static function environments(): iterable
    {
        yield 'nothing set' => [null, null, true, true];
        yield 'another instrumentation disabled' => [['pdo'], null, true, true];
        yield 'redis disabled' => [['pdo', 'redis'], null, false, true];
        yield 'all disabled' => [['all'], null, false, true];
        yield 'without query text' => [null, false, true, false];
        yield 'with query text' => [null, true, true, true];
    }
}
