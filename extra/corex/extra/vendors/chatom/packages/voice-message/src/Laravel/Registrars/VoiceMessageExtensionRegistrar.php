<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers Chatom voice-message Packman extension facets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by VoiceMessageServiceProvider.')]
final class VoiceMessageExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        if (! $app->resolved(PluginInspector::class) || ! in_array(VoiceMessagePlugin::class, Plugins::registered($app), true)) {
            ExtensionRegistrar::builtInFor($app, VoiceMessagePlugin::class);
        }
        Plugins::add($app, VoiceMessagePlugin::class);
    }
}
