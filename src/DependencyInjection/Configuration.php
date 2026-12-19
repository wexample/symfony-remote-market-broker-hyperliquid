<?php

namespace Wexample\SymfonyRemoteMarketBrokerHyperliquid\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerHyperliquid\Service\HyperliquidBroker;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_market_broker_hyperliquid');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue(HyperliquidBroker::DEFAULT_URL)->info('Where the API of Hyperliquid answers.')->end()
                ->scalarNode('address')->defaultValue('%env(default::HYPERLIQUID_ADDRESS)%')->info('The address of the account, public: no key is needed to read it. Empty, the broker reads Unconfigured.')->end()
            ->end()
            ->append(ClientOptionsConfigHelper::createNode());

        return $treeBuilder;
    }
}
