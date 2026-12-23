<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Wordpress\Configuration\Config;

use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Wordpress\Configuration\WordpressConfiguration;
use Override;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * @implements ComponentProvider<InstrumentationConfiguration>
 */
final class InstrumentationConfigurationWordpress implements ComponentProvider
{
    /**
     * @param array{
     *     enabled?: bool,
     *     capture_db_query_text?: bool,
     * } $properties
     */
    #[Override]
    public function createPlugin(array $properties, Context $context): InstrumentationConfiguration
    {
        return new WordpressConfiguration(
            enabled: $properties['enabled'] ?? true,
            captureDbQueryText: $properties['capture_db_query_text'] ?? false,
        );
    }

    #[Override]
    public function getConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition
    {
        $node = $builder->arrayNode('wordpress')->canBeDisabled();
        $node
            ->children()
                ->booleanNode('capture_db_query_text')->defaultFalse();

        return $node;
    }
}
