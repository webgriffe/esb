<?php

/** @noinspection NullPointerExceptionInspection */
declare(strict_types=1);

namespace Webgriffe\Esb;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class FlowConfiguration implements ConfigurationInterface
{
    /**
     * Generates the configuration tree builder.
     *
     * @return TreeBuilder The tree builder
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('flows');
        $rootNode = $treeBuilder->getRootNode();
        $rootNode
            ->useAttributeAsKey('name')
            ->arrayPrototype()
                ->children()
                    ->scalarNode('description')->isRequired()->cannotBeEmpty()->end()
                    ->variableNode('es_index_settings')->defaultNull()->end()
                    ->variableNode('es_index_mapping')->defaultNull()->end()
                    ->variableNode('es_index_aliases')->defaultNull()->end()
                    ->arrayNode('producer')
                        ->children()
                            ->scalarNode('service')->isRequired()->end()
                            ->integerNode('batch_size')->min(1)->defaultValue(1000)->end()
                        ->end()
                    ->end()
                    ->arrayNode('worker')
                        ->children()
                            ->scalarNode('service')->isRequired()->end()
                            ->integerNode('instances')->min(1)->defaultValue(1)->end()
                            ->integerNode('error_retry_delay')->min(0)->defaultValue(0)->end()
                            ->integerNode('release_delay')->min(0)->defaultValue(0)->setDeprecated(
                                'webgriffe/esb',
                                '2.3',
                                'The child node "%node%" at path "%path%" is deprecated. Use "error_retry_delay" instead.'
                            )->end()
                            ->integerNode('max_retry')->min(1)->defaultValue(5)->end()
                        ->end()
                    ->end()
                    ->arrayNode('dependencies')
                        ->canBeDisabled()
                        ->children()
                            ->arrayNode('flows')->scalarPrototype()->end()->end()
                            ->integerNode('delay_after_idle_time')->min(0)->defaultValue(1000)->end()
                            ->integerNode('initial_polling_interval')->min(1)->defaultValue(1000)->end()
                            ->integerNode('maximum_polling_interval')->min(0)->defaultValue(60000)->end()
                            ->floatNode('polling_interval_multiplier')->min(1)->defaultValue(2)->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
        return $treeBuilder;
    }
}
