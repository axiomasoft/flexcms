<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Plugins;

use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Plugins\CorePlugin;
use FlexStore\Storefront\Events\OrderPlacedConsumer;
use Override;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

/**
 * Registers Storefront's single OutboxConsumer contribution (`flexstore.order_placed`)
 * into Commerz's `outbox_consumer` contribution kind via Packman.
 */
final class StorefrontPlugin implements ExtensionPlugin
{
    public const string ID = 'flexstore.storefront';

    #[Override]
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: self::ID,
            version: '0.1.0',
            requires: [CorePlugin::ID],
            resourceRoot: dirname(__DIR__, 2),
            databases: ['pgsql'],
        );
    }

    #[Override]
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contribute(OutboxConsumer::KIND, OrderPlacedConsumer::class);
    }
}
