<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\Config;

use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Instrumentation\PDO\Configuration\PDOConfiguration;
use Override;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * @implements ComponentProvider<InstrumentationConfiguration>
 */
final class InstrumentationConfigurationPDO implements ComponentProvider
{
    /**
     * @param array{
     *     enabled?: bool,
     *     distribute_statement_to_linked_spans?: bool,
     * } $properties
     */
    #[Override]
    public function createPlugin(array $properties, Context $context): InstrumentationConfiguration
    {
        return new PDOConfiguration(
            enabled: $properties['enabled'] ?? true,
            distributeStatementToLinkedSpans: $properties['distribute_statement_to_linked_spans'] ?? false,
        );
    }

    /**
     * @psalm-suppress PossiblyNullReference,UndefinedInterfaceMethod
     */
    #[Override]
    public function getConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition
    {
        $node = $builder->arrayNode('pdo');
        $node
            ->canBeDisabled()
            ->children()
                ->booleanNode('distribute_statement_to_linked_spans')->defaultFalse()
        ;

        return $node;
    }
}
