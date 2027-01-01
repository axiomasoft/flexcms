<?php

declare(strict_types=1);

namespace Flex\Chat;

use Chatom\Channels\Contracts\Channels;
use Chatom\Messages\Contracts\Messages;
use Chatom\Spaces\Contracts\Spaces;
use Flex\Access\Contracts\AccessChecker;
use Flex\Chat\Config\ChatConfigSection;
use Flex\Chat\Contracts\ChatCapabilities;
use Flex\Chat\Contracts\ChatGateway;
use Flex\Chat\Data\ChatHostDatabase;
use Flex\Chat\Data\ChatomTables;
use Flex\Chat\Data\ChatOptions;
use Flex\Chat\Filament\ChatPanelContribution;
use Flex\Chat\Internal\ChatomGateway;
use Flex\Chat\Internal\FlexTenantContextBridge;
use Flex\Chat\Internal\InstalledChatCapabilities;
use Flex\Chat\Schema\ChatomMigrationResolver;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Schema\Contracts\VendorMigrationResolver;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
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

        $this->app->singleton(
            ChatGateway::class,
            static fn (Application $app): ChatGateway => new ChatomGateway(
                spaces: $app->make(Spaces::class),
                channels: $app->make(Channels::class),
                messages: $app->make(Messages::class),
            ),
        );

        $this->app->singleton(
            SiteSpaceRepository::class,
            static fn (Application $app): SiteSpaceRepository => new SiteSpaceRepository(
                runner: $app->bound(ExecutionContextRunner::class) ? $app->make(ExecutionContextRunner::class) : null,
            ),
        );

        $this->app->singleton(
            ChatManager::class,
            static fn (Application $app): ChatManager => new ChatManager(
                gateway: $app->make(ChatGateway::class),
                spaces: $app->make(SiteSpaceRepository::class),
                accessChecker: $app->make(AccessChecker::class),
            ),
        );

        Configuration::bind($this->app, 'chatom', ChatomTables::class, ChatomTables::fromArray(...));
        $this->app->singleton(ChatomMigrationResolver::class);
        $this->app->tag(ChatomMigrationResolver::class, VendorMigrationResolver::class);

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->installFeature('chat');
                $registry->register(ChatPanelContribution::contribution());
            });
        }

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
