<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers Chatom webhooks Packman extension facets, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by WebhooksServiceProvider.')]
final class WebhooksExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        if (! $app->resolved(PluginInspector::class) || ! in_array(WebhooksPlugin::class, Plugins::registered($app), true)) {
            ExtensionRegistrar::builtInFor($app, WebhooksPlugin::class);
        }
        Plugins::add($app, WebhooksPlugin::class);
    }
}
