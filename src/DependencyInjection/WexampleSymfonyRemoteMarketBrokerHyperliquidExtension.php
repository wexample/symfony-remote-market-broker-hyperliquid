<?php

namespace Wexample\SymfonyRemoteMarketBrokerHyperliquid\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerHyperliquid\Service\HyperliquidBroker;

class WexampleSymfonyRemoteMarketBrokerHyperliquidExtension extends AbstractWexampleSymfonyExtension
{
    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('wexample_symfony_remote_market_broker_hyperliquid.url', $config['url']);
        $container->setParameter('wexample_symfony_remote_market_broker_hyperliquid.address', $config['address']);

        $this->loadConfig(
            __DIR__,
            $container
        );

        $container->getDefinition(HyperliquidBroker::class)
            ->setArgument('$options', ClientOptionsConfigHelper::createDefinition($config['options']));
    }
}
