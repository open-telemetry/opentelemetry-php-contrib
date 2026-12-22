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
    public function test_declarative_configuration(array $yaml, bool $enabled, bool $captureQueryText, array $disabledClients = []): void
    {
        $provider = new FileConfiguration();
        /** @psalm-suppress InvalidArgument Psalm 7 reads the builder's parent from its constructor, and it has none here. */
        $node = $provider->getConfig($this->createStub(ComponentProviderRegistry::class), new NodeBuilder());
        $this->assertSame('redis', $node->getNode(true)->getName());

        /** @var array{enabled?: bool, capture_query_text?: bool, disabled_clients?: list<string>} $properties */
        $properties = (new Processor())->process($node->getNode(true), [$yaml]);
        $configuration = $provider->createPlugin($properties, new Context());

        $this->assertInstanceOf(RedisConfiguration::class, $configuration);
        $this->assertSame($enabled, $configuration->enabled);
        $this->assertSame($captureQueryText, $configuration->captureQueryText);
        $this->assertSame($disabledClients, $configuration->disabledClients);
    }

    public static function files(): iterable
    {
        yield 'nothing set' => [[], true, true];
        yield 'disabled' => [['enabled' => false], false, true];
        yield 'without query text' => [['capture_query_text' => false], true, false];
        yield 'everything set' => [['enabled' => true, 'capture_query_text' => true, 'disabled_clients' => []], true, true];
        yield 'one client disabled' => [['disabled_clients' => ['predis']], true, true, ['predis']];
        yield 'two clients disabled, in any case' => [['disabled_clients' => ['PhpRedis', 'relay']], true, true, ['phpredis', 'relay']];
    }

    public function test_declarative_configuration_has_defaults_for_what_is_missing(): void
    {
        $configuration = (new FileConfiguration())->createPlugin([], new Context());

        $this->assertInstanceOf(RedisConfiguration::class, $configuration);
        $this->assertTrue($configuration->enabled);
        $this->assertTrue($configuration->captureQueryText);
        $this->assertSame([], $configuration->disabledClients);
    }

    /**
     * @param list<string>|null $disabled
     */
    #[DataProvider('environments')]
    public function test_environment_configuration(?array $disabled, ?bool $capture, bool $enabled, bool $captureQueryText, array $disabledClients = []): void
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
        $this->assertSame($disabledClients, $configuration->disabledClients);
    }

    public static function environments(): iterable
    {
        yield 'nothing set' => [null, null, true, true];
        yield 'another instrumentation disabled' => [['pdo'], null, true, true, ['pdo']];
        yield 'redis disabled' => [['pdo', 'redis'], null, false, true, ['pdo', 'redis']];
        yield 'all disabled' => [['all'], null, false, true, ['all']];
        yield 'one client disabled' => [['predis'], null, true, true, ['predis']];
        yield 'two clients disabled, in any case' => [['PhpRedis', 'relay'], null, true, true, ['phpredis', 'relay']];
        yield 'without query text' => [null, false, true, false];
        yield 'with query text' => [null, true, true, true];
    }
}
