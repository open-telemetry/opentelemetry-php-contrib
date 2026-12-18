<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Unit\Configuration;

use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoaderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\Config\InstrumentationConfigurationPDO as FileConfiguration;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\ConfigEnv\InstrumentationConfigurationPDO as EnvConfiguration;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\PDOConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Processor;

final class ConfigurationTest extends TestCase
{
    #[DataProvider('files')]
    public function test_declarative_configuration(array $yaml, bool $enabled, bool $distribute): void
    {
        $provider = new FileConfiguration();
        /** @psalm-suppress InvalidArgument Psalm 7 reads the builder's parent from its constructor, and it has none here. */
        $node = $provider->getConfig($this->createStub(ComponentProviderRegistry::class), new NodeBuilder());
        $this->assertSame('pdo', $node->getNode(true)->getName());

        /** @var array{enabled?: bool, distribute_statement_to_linked_spans?: bool} $properties */
        $properties = (new Processor())->process($node->getNode(true), [$yaml]);
        $configuration = $provider->createPlugin($properties, new Context());

        $this->assertInstanceOf(PDOConfiguration::class, $configuration);
        $this->assertSame($enabled, $configuration->enabled);
        $this->assertSame($distribute, $configuration->distributeStatementToLinkedSpans);
    }

    public static function files(): iterable
    {
        yield 'nothing set' => [[], true, false];
        yield 'disabled' => [['enabled' => false], false, false];
        yield 'query text on linked spans' => [['distribute_statement_to_linked_spans' => true], true, true];
        yield 'everything set' => [['enabled' => true, 'distribute_statement_to_linked_spans' => false], true, false];
    }

    public function test_declarative_configuration_has_defaults_for_what_is_missing(): void
    {
        $configuration = (new FileConfiguration())->createPlugin([], new Context());

        $this->assertInstanceOf(PDOConfiguration::class, $configuration);
        $this->assertTrue($configuration->enabled);
        $this->assertFalse($configuration->distributeStatementToLinkedSpans);
    }

    /**
     * @param list<string>|null $disabled
     */
    #[DataProvider('environments')]
    public function test_environment_configuration(?array $disabled, ?bool $distributeSetting, bool $enabled, bool $distribute): void
    {
        $env = $this->createStub(EnvResolver::class);
        $env->method('list')->willReturn($disabled);
        $env->method('bool')->willReturn($distributeSetting);

        $loader = new EnvConfiguration();
        $configuration = $loader->load($env, $this->createStub(EnvComponentLoaderRegistry::class), new Context());

        $this->assertSame(PDOConfiguration::class, $loader->name());
        $this->assertInstanceOf(PDOConfiguration::class, $configuration);
        $this->assertSame($enabled, $configuration->enabled);
        $this->assertSame($distribute, $configuration->distributeStatementToLinkedSpans);
    }

    public static function environments(): iterable
    {
        yield 'nothing set' => [null, null, true, false];
        yield 'another instrumentation disabled' => [['redis'], null, true, false];
        yield 'pdo disabled' => [['redis', 'pdo'], null, false, false];
        yield 'all disabled' => [['all'], null, false, false];
        yield 'query text on linked spans' => [null, true, true, true];
        yield 'no query text on linked spans' => [null, false, true, false];
    }
}
