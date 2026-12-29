<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Logs\Monolog\Config;

use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Logs\Monolog\Handler;
use OpenTelemetry\Contrib\Logs\Monolog\HandlerConfiguration;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * The configuration of the handler in a declarative configuration file:
 *
 *     instrumentation/development:
 *       php:
 *         monolog:
 *           attribute_mode: otel
 *
 * @implements ComponentProvider<InstrumentationConfiguration>
 */
final class HandlerComponentProvider implements ComponentProvider
{
    /**
     * @param array{
     *     attribute_mode?: string,
     * } $properties
     *
     * @psalm-suppress MoreSpecificImplementedParamType
     */
    public function createPlugin(array $properties, Context $context): InstrumentationConfiguration
    {
        return new HandlerConfiguration(
            mode: $properties['attribute_mode'] ?? Handler::DEFAULT_MODE,
        );
    }

    /**
     * @psalm-suppress PossiblyNullReference,UndefinedInterfaceMethod
     */
    public function getConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition
    {
        $node = $builder->arrayNode('monolog');
        $node
            ->children()
                ->enumNode('attribute_mode')->values(Handler::MODES)->defaultValue(Handler::DEFAULT_MODE)
        ;

        return $node;
    }
}
