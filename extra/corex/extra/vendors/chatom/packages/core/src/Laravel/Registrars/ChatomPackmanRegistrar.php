<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Chatom\Plugins\Internal\ChatomPluginActivationGate;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\PackmanServiceProvider;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;

/** Ensures Packman foundation providers are registered before Chatom registrars execute. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomPackmanRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        ExtensionRegistrar::addActivationGate($app, ChatomPluginActivationGate::class);

        foreach ([
            PackmanServiceProvider::class,
            PluginsServiceProvider::class,
            SchemaServiceProvider::class,
            PanelsServiceProvider::class,
        ] as $provider) {
            $app->register($provider);
        }
    }

    public function boot(Application $app): void {}
}
