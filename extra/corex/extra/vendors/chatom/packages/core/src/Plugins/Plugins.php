<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Exceptions\Registry\RegistryFrozenException;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/**
 * Registration entry for plugin service providers: `Plugins::add($this->app, AcmeBadgePlugin::class)` from
 * ServiceProvider::register(). Only class names are stored; the graph compiler instantiates them.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class Plugins
{
    private const string KEY = 'chatom.plugins';

    /**
     * Idempotent per class; refused once the definitions are resolved.
     *
     * @param  string  ...$plugins  classes implementing ExtensionPlugin
     *
     * @throws InvalidPluginException
     */
    public static function add(Application $app, string ...$plugins): void
    {
        $known = self::registered($app);

        foreach ($plugins as $plugin) {
            if (! is_a($plugin, ExtensionPlugin::class, true)) {
                throw InvalidPluginException::notAPlugin($plugin);
            }

            if (in_array($plugin, $known, true)) {
                continue;
            }

            if ($app->resolved(RuntimeDefinitions::class)) {
                throw new LogicException('Plugins must register before definitions are resolved.');
            }
            $known[] = $plugin;

            if (! is_a($plugin, ChatomExtension::class, true) && ! $app->resolved(PluginInspector::class)) {
                try {
                    ExtensionRegistrar::builtInFor($app, $plugin);
                } catch (RegistryFrozenException) {
                    // Packman catalog is already sealed; Chatom still compiles its own graph.
                }
            }
        }
        $app->instance(self::KEY, $known);
    }

    /**
     * Registration order, which is not significant: the compiler sorts the graph.
     *
     * @return list<class-string<ExtensionPlugin>>
     */
    public static function registered(Application $app): array
    {
        $registered = $app->bound(self::KEY) ? $app->make(self::KEY) : [];

        if (! is_array($registered)) {
            throw new LogicException('Invalid registered plugins.');
        }
        $plugins = [];
        foreach ($registered as $plugin) {
            if (! is_string($plugin) || ! is_a($plugin, ExtensionPlugin::class, true)) {
                throw new LogicException('Invalid registered plugin class.');
            }
            $plugins[] = $plugin;
        }

        return $plugins;
    }
}
