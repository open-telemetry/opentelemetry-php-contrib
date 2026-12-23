<?php

declare(strict_types=1);

use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\Contrib\Logs\Monolog\Config\HandlerComponentProvider;
use OpenTelemetry\Contrib\Logs\Monolog\Handler;
use OpenTelemetry\Contrib\Logs\Monolog\HandlerConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * @covers \OpenTelemetry\Contrib\Logs\Monolog\Config\HandlerComponentProvider
 */
class HandlerComponentProviderTest extends TestCase
{
    public function test_node_is_named_monolog(): void
    {
        $this->assertSame('monolog', $this->process([])['name']);
    }

    public function test_mode_is_the_default_when_it_is_not_given(): void
    {
        $this->assertSame(Handler::DEFAULT_MODE, $this->load([])->mode);
        $this->assertSame(Handler::DEFAULT_MODE, $this->create([])->mode);
    }

    public function test_mode_is_read(): void
    {
        $this->assertSame(Handler::MODE_OTEL, $this->load(['attribute_mode' => 'otel'])->mode);
    }

    public function test_mode_that_is_not_known_is_refused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['attribute_mode' => 'other']);
    }

    private function load(array $config): HandlerConfiguration
    {
        return $this->create($this->process($config)['properties']);
    }

    private function create(array $properties): HandlerConfiguration
    {
        /** @psalm-suppress InvalidArgument the properties are what the node gives */
        $configuration = (new HandlerComponentProvider())->createPlugin($properties, new Context());
        $this->assertInstanceOf(HandlerConfiguration::class, $configuration);

        return $configuration;
    }

    /**
     * @return array{name: string, properties: array}
     */
    private function process(array $config): array
    {
        /** @psalm-suppress InvalidArgument a builder that has no parent */
        $definition = (new HandlerComponentProvider())->getConfig($this->createMock(ComponentProviderRegistry::class), new NodeBuilder());
        $node = $definition->getNode(true);

        return ['name' => $node->getName(), 'properties' => (new Processor())->process($node, [$config])];
    }
}
