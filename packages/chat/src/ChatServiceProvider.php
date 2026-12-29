<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use Chatom\Channels\Contracts\Channels;
use Chatom\Spaces\Contracts\Spaces;
use CoreX\Chat\Contracts\ChatGateway;
use CoreX\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Chat\Filament\ChatPanelContribution;
use FlexCMS\Sites\Capabilities\SiteCapabilities;
use FlexCMS\Sites\Contracts\ModulePermissionContributor;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class ChatServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SchemaSets::class);

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('chat');
                $registry->register(ChatPanelContribution::contribution());
            });
        }

        $this->app->bind(SiteChatContext::class, static function (Application $app): SiteChatContext {
            if (! $app->bound(SiteScope::class)) {
                throw new \LogicException('chat.site_scope_missing');
            }

            return SiteChatContext::fromSiteScope($app->make(SiteScope::class));
        });

        $this->app->singleton(SiteChatChannelService::class, static function (Application $app): SiteChatChannelService {
            return new SiteChatChannelService(
                spaces: $app->make(Spaces::class),
                channels: $app->make(Channels::class),
            );
        });
        $this->app->singleton(SiteSpaceRepository::class);
        $this->app->bind(ChatManager::class, static fn (Application $app): ChatManager => new ChatManager(
            gateway: $app->make(ChatGateway::class),
            spaces: $app->make(SiteSpaceRepository::class),
        ));

        if (class_exists(SiteCapabilities::class)) {
            $this->app->afterResolving(SiteCapabilities::class, static function (SiteCapabilities $capabilities): void {
                $capabilities->enable('chat');
            });
        }

        if (interface_exists(ModulePermissionContributor::class)) {
            $this->app->singleton('chat.permission_contributor', static fn (): ModulePermissionContributor => new class implements ModulePermissionContributor
            {
                public function modulePermissions(): array
                {
                    return ChatModule::RIGHTS;
                }
            });
            $this->app->tag('chat.permission_contributor', ModulePermissionContributor::class);
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../blocks/ChatWidget/views', 'chat');
        if ($this->app->bound('view')) {
            $this->app->make('view')->addNamespace('chat-admin', __DIR__.'/../resources/views');
        }
    }
}
