<?php

declare(strict_types=1);

namespace Flex\Chat;

use Flex\Chat\Config\ChatConfigSection;
use Flex\Chat\Contracts\ChatCapabilities;
use Flex\Chat\Contracts\ChatGateway;
use Flex\Chat\Data\ChatHostDatabase;
use Flex\Chat\Data\ChatomTables;
use Flex\Chat\Data\ChatOptions;
use Flex\Chat\Internal\ChatomGateway;
use Flex\Chat\Internal\FlexTenantContextBridge;
use Flex\Chat\Internal\InstalledChatCapabilities;
use Flex\Chat\Schema\ChatomMigrationResolver;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Panels\Laravel\PanelContributions;
use Flex\Schema\Contracts\VendorMigrationResolver;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class ChatServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chat.php', 'flexcms-chat');

        $config = $this->app->make(ConfigRepository::class);
        if (! $config->has('chatom.tenancy.context')) {
            $config->set('chatom.tenancy.context', FlexTenantContextBridge::class);
        }

        Configuration::register($this->app, new ChatConfigSection);
        Configuration::bind($this->app, 'database', ChatHostDatabase::class, ChatHostDatabase::fromArray(...));

        $options = $this->app->make(ChatOptions::class);
        $capabilities = new InstalledChatCapabilities($options);
        if ($options->registerProviders && (! $this->app->runningInConsole() || $this->app->make(ChatHostDatabase::class)->canRegisterProviders)) {
            foreach ($capabilities->providers() as $provider) {
                $this->app->register($provider);
            }
        }

        $this->app->instance(ChatCapabilities::class, $capabilities);

        $this->app->singleton(ChatGateway::class, ChatomGateway::class);

        $this->app->scoped(SiteSpaceRepository::class);
        $this->app->scoped(ChatManager::class);

        Configuration::bind($this->app, 'chatom', ChatomTables::class, ChatomTables::fromArray(...));
        $this->app->singleton(ChatomMigrationResolver::class);
        $this->app->tag(ChatomMigrationResolver::class, VendorMigrationResolver::class);

        PanelContributions::register($this->app, ChatModule::class, feature: 'chat');

        $siteCapabilitiesClass = 'Flex'.'\\Site\\Capabilities\\SiteCapabilities';
        if (class_exists($siteCapabilitiesClass)) {
            $this->app->afterResolving($siteCapabilitiesClass, static function (object $capabilities): void {
                if (is_callable([$capabilities, 'enable'])) {
                    $capabilities->enable('chat');
                }
            });
            if ($this->app->resolved($siteCapabilitiesClass)) {
                $capabilities = $this->app->make($siteCapabilitiesClass);
                $capabilities->enable('chat');
            }
        }

        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
    }
}
