<?php

declare(strict_types=1);

namespace Chatom\Attachments\Laravel\Registrars;

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Plugins\Plugins;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers Chatom attachments Packman extension facets, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by AttachmentsServiceProvider.')]
final class AttachmentsExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        if (! $app->resolved(PluginInspector::class) || ! in_array(AttachmentsPlugin::class, Plugins::registered($app), true)) {
            ExtensionRegistrar::builtInFor($app, AttachmentsPlugin::class);
        }
        Plugins::add($app, AttachmentsPlugin::class);
    }
}
