<?php

declare(strict_types=1);

namespace Chatom\Forum\Laravel\Registrars;

use Chatom\Forum\Configuration\ForumOptions;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Schema\ForumSchemaSets;
use Chatom\Plugins\Plugins;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers Chatom forum Packman extension facets, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by ForumServiceProvider.')]
final class ForumExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        if (! $app->resolved(PluginInspector::class) || ! in_array(ForumPlugin::class, Plugins::registered($app), true)) {
            ExtensionRegistrar::builtInFor($app, ForumPlugin::class);
        }

        $app->singletonIf(ForumSchemaSets::class, static fn (Application $app): ForumSchemaSets => new ForumSchemaSets(
            connectionResolver: static fn (): ?string => $app->bound(ForumOptions::class) ? $app->make(ForumOptions::class)->connection : null,
        ));
        Plugins::add($app, ForumPlugin::class);
    }
}
