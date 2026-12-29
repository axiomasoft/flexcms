<?php

declare(strict_types=1);

namespace Chatom\Poll\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\Poll\PollPlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers Chatom poll Packman extension facets, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by PollServiceProvider.')]
final class PollExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        if (! $app->resolved(PluginInspector::class) || ! in_array(PollPlugin::class, Plugins::registered($app), true)) {
            ExtensionRegistrar::builtInFor($app, PollPlugin::class);
        }
        Plugins::add($app, PollPlugin::class);
    }
}
