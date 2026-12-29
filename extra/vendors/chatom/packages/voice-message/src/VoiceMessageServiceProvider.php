<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage;

use Chatom\VoiceMessage\Laravel\Registrars\VoiceMessageExtensionRegistrar;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;

/**
 * Voice-message package service provider. Delegates wiring to focused PackageRegistrars.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class VoiceMessageServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /**
     * The registry slug this package owns.
     */
    public const string SLUG = VoiceMessagePlugin::ID;

    public const array CONFIG_SECTIONS = VoiceMessagePlugin::CONFIG_SECTIONS;

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        VoiceMessageExtensionRegistrar::class,
    ];

    public function register(): void
    {
        $this->registerPackageRegistrars();
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-voice-message.php' => $this->app->configPath('chatom-voice-message.php')], 'chatom-voice-message-config');
        }
    }
}
