<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\Config;

use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use Override;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * @implements ComponentProvider<InstrumentationConfiguration>
 */
final class InstrumentationConfigurationRedis implements ComponentProvider
{
    /**
     * @param array{
     *     enabled?: bool,
     *     capture_query_text?: bool,
     *     disabled_clients?: list<string>,
     * } $properties
     */
    #[Override]
    public function createPlugin(array $properties, Context $context): InstrumentationConfiguration
    {
        return new RedisConfiguration(
            enabled: $properties['enabled'] ?? true,
            captureQueryText: $properties['capture_query_text'] ?? true,
            disabledClients: array_map(strtolower(...), $properties['disabled_clients'] ?? []),
        );
    }

    /**
     * @psalm-suppress PossiblyNullReference,UndefinedInterfaceMethod
     */
    #[Override]
    public function getConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition
    {
        $node = $builder->arrayNode('redis');
        $node
            ->canBeDisabled()
            ->children()
                ->booleanNode('capture_query_text')->defaultTrue()->end()
                ->arrayNode('disabled_clients')->scalarPrototype()
        ;

        return $node;
    }
}
