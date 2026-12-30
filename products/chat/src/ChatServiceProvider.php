<?php

declare(strict_types=1);

namespace FlexChat;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Channels\Contracts\Channels;
use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Messages\Contracts\Messages;
use Chatom\Poll\PollServiceProvider;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use FlexChat\Contracts\ChatCapabilities;
use FlexChat\Contracts\ChatGateway;
use FlexChat\Filament\ChatPanelContribution;
use FlexChat\Internal\ChatomGateway;
use FlexChat\Internal\CoreXTenantContextBridge;
use FlexChat\Internal\InstalledChatCapabilities;
use FlexChat\Schema\ChatomMigrationResolver;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Foundation\Context\ExecutionContextRunner;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Schema\Contracts\VendorMigrationResolver;
use FlexCMS\Site\Capabilities\SiteCapabilities;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class ChatServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chat.php', 'flexchat');

        $config = $this->app->make(ConfigRepository::class);
        if (! $config->has('chatom.tenancy.context')) {
            $config->set('chatom.tenancy.context', CoreXTenantContextBridge::class);
        }

        $rawModules = $config->get('flexchat.modules', []);
        /** @var array<string, bool> $moduleFlags */
        $moduleFlags = [];
        if (is_array($rawModules)) {
            foreach ($rawModules as $k => $v) {
                $moduleFlags[(string) $k] = (bool) $v;
            }
        }

        if ((bool) $config->get('flexchat.register_chatom_providers', true)) {
            $this->registerChatomProviders($moduleFlags);
        }

        $this->app->singleton(
            ChatCapabilities::class,
            static fn (): ChatCapabilities => new InstalledChatCapabilities($moduleFlags),
        );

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
                accessChecker: $app->bound(AccessChecker::class) ? $app->make(AccessChecker::class) : null,
            ),
        );

        if (interface_exists(VendorMigrationResolver::class)) {
            $this->app->singleton(ChatomMigrationResolver::class);
            $this->app->tag(ChatomMigrationResolver::class, VendorMigrationResolver::class);
        }

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->enableFeature('chat');
                $registry->register(ChatPanelContribution::contribution());
            });
        }

        if (class_exists(SiteCapabilities::class)) {
            $this->app->afterResolving(SiteCapabilities::class, static function (SiteCapabilities $capabilities): void {
                $capabilities->enable('chat');
            });
            if ($this->app->resolved(SiteCapabilities::class)) {
                $this->app->make(SiteCapabilities::class)->enable('chat');
            }
        }

        SchemaExtensions::registerProviders($this->app, SchemaSets::class);
    }

    /** @param array<string, bool> $flags */
    private function registerChatomProviders(array $flags): void
    {
        if (class_exists(ChatomServiceProvider::class)) {
            $this->app->register(ChatomServiceProvider::class);
        }

        $optional = [
            'attachments' => AttachmentsServiceProvider::class,
            'forum' => ForumServiceProvider::class,
            'poll' => PollServiceProvider::class,
            'voice_message' => VoiceMessageServiceProvider::class,
            'webhooks' => WebhooksServiceProvider::class,
        ];

        foreach ($optional as $key => $provider) {
            if (($flags[$key] ?? true) && class_exists($provider)) {
                $this->app->register($provider);
            }
        }
    }
}
