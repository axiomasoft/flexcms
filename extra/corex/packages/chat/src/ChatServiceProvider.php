<?php

declare(strict_types=1);

namespace CoreX\Chat;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Channels\Contracts\Channels;
use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Messages\Contracts\Messages;
use Chatom\Poll\PollServiceProvider;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use CoreX\Chat\Contracts\ChatCapabilities;
use CoreX\Chat\Contracts\ChatGateway;
use CoreX\Chat\Internal\ChatomGateway;
use CoreX\Chat\Internal\CoreXTenantContextBridge;
use CoreX\Chat\Internal\InstalledChatCapabilities;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
final class ChatServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/corex-chat.php', 'corex-chat');

        $config = $this->app->make(ConfigRepository::class);

        if (! $config->has('chatom.tenancy.context')) {
            $config->set('chatom.tenancy.context', CoreXTenantContextBridge::class);
        }

        $rawModules = $config->get('corex-chat.modules', []);
        /** @var array<string, bool> $moduleFlags */
        $moduleFlags = [];

        if (is_array($rawModules)) {
            foreach ($rawModules as $k => $v) {
                $moduleFlags[(string) $k] = (bool) $v;
            }
        }

        if ((bool) $config->get('corex-chat.register_chatom_providers', true)) {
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
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/corex-chat.php' => config_path('corex-chat.php'),
        ], 'corex-chat-config');
    }

    /** @param  array<string, bool>  $flags */
    private function registerChatomProviders(array $flags): void
    {
        $this->app->register(ChatomServiceProvider::class);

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
