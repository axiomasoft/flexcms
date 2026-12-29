<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Diagnostics\ChatomDoctorCheck;
use Chatom\Plugins\ChatomCorePlugin;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Plugins;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Schema\ChatomSchemaSets;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Search\Internal\SearchPlugin;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Doctor\Laravel\DoctorChecks;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Registry\PanelCatalogue;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers Chatom's Packman extension descriptor, code plugins, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomExtensionRegistrar implements PackageRegistrar
{
    /** Container id of the host's packman-panels provider tag, bound by ChatomServiceProvider::register(). */
    public const string PROVIDER_TAG = 'chatom.packman-panels.provider-tag';

    public function register(Application $app): void
    {
        ExtensionRegistrar::builtInFor($app, ChatomCorePlugin::class, BroadcastingPlugin::class, PresencePlugin::class, SearchPlugin::class);
        $app->singletonIf(ChatomSchemaSets::class, static fn (Application $app): ChatomSchemaSets => new ChatomSchemaSets(
            spaceMigrationsResolver: static fn (): ?string => $app->bound(SchemaPaths::class) ? $app->make(SchemaPaths::class)->spaceMigrations : null,
            compiledSchemaResolver: static fn (): ?CompiledSchema => $app->bound(CompiledSchema::class) ? $app->make(CompiledSchema::class) : null,
        ));
        DoctorChecks::register($app, ChatomDoctorCheck::class);

        $app->beforeResolving(PanelCatalogue::class, static function () use ($app): void {
            self::registerPanelDescriptors($app);
        });

        // Core adapters: class-strings only, no I/O. The host picks a driver by name (`chatom.drivers.*`).
        Plugins::add($app, BroadcastingPlugin::class, PresencePlugin::class, SearchPlugin::class);
    }

    /** Packman's builder registration and the descriptor catalogue are separate surfaces. */
    private static function registerPanelDescriptors(Application $app): void
    {
        if ($app->bound('chatom.space-descriptors.registered')) {
            return;
        }

        $tag = Values::string($app->make(self::PROVIDER_TAG));
        $tagged = [];
        foreach ($app->make(PluginInspector::class)->describe() as $plugin) {
            if ($plugin->class !== ChatomCorePlugin::class && ! is_a($plugin->class, ChatomExtension::class, true)) {
                continue;
            }

            foreach ($plugin->facets->panelProviders ?? [] as $class) {
                if (! isset($tagged[$class]) && is_subclass_of($class, BuilderPanelProvider::class) && is_subclass_of($class, PanelProvider::class)) {
                    $app->singletonIf($class, static fn (Application $app): PanelProvider => new $class($app));
                    $app->tag([$class], $tag);
                    $tagged[$class] = true;
                }
            }
        }
        $app->instance('chatom.space-descriptors.registered', true);
    }

    public function boot(Application $app): void {}
}
