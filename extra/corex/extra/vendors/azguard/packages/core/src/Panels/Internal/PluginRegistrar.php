<?php

declare(strict_types=1);

namespace AzGuard\Panels\Internal;

use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Plugins\PluginConflictException;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Plugins\PluginContext;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use ReflectionClass;

/**
 * @internal Instantiates, validates, and registers panel plugins onto a PanelBuilder, enforcing unique ids and
 * reserved `azguard/` ownership.
 */
#[Internal]
final class PluginRegistrar
{
    private const string PLUGIN_ID = '/\A[a-z0-9][a-z0-9_.-]*(\/[a-z0-9][a-z0-9_.-]*)?\z/';

    private const int PLUGIN_ID_BYTES = 128;

    /**
     * Runs `register()` of every plugin of the panel and seals the recipe.
     *
     * Plugins of the panel provider register first, then the ones `configure` for all panels attaches unless the
     * panel keeps them off, then the ones a plugin attached while it registered, until no new plugin appears. A
     * plugin registers on its own copy, so what it keeps while registering on one panel is not seen on another.
     *
     * @throws DefinitionException when a plugin cannot be created or its id is malformed
     * @throws PluginConflictException when two plugins of the panel share an id, or a plugin outside the package
     *                                 takes an id of the reserved `azguard/` prefix
     */
    public function register(PanelRecipe $recipe, PanelBuilder $builder, Container $container, string $buildId): void
    {
        $panel = $recipe->panelId();
        $detached = $recipe->withoutPlugins();
        $queue = [
            ...array_map(static fn (Plugin|string $plugin): array => [$plugin, false], $recipe->plugins(PanelRecipe::PROVIDER)),
            ...array_map(static fn (Plugin|string $plugin): array => [$plugin, true], $recipe->plugins(PanelRecipe::CONFIGURE)),
        ];
        $attached = [];
        $nested = 0;

        while ($queue !== []) {
            foreach ($queue as [$declared, $detachable]) {
                $plugin = $this->instance($panel, $declared, $container);
                $id = $this->pluginId($panel, $plugin);

                if ($detachable && in_array($id, $detached, true)) {
                    continue;
                }

                if (isset($attached[$id])) {
                    throw new PluginConflictException(
                        'Panel "'.$panel.'" has two plugins with the id "'.$id.'" ('.$attached[$id]::class.' and '
                        .$plugin::class.'): attach the plugin once.',
                    );
                }

                $this->assertIdOwned($panel, $id, $plugin);
                $context = new PluginContext($panel, $id, $buildId);
                $attached[$id] = $plugin;

                $recipe->during($recipe->attach($id), static fn () => $plugin->register($builder, $context));
            }

            $byPlugins = $recipe->plugins(PanelRecipe::PLUGIN);
            $queue = array_map(static fn (Plugin|string $plugin): array => [$plugin, false], array_slice($byPlugins, $nested));
            $nested = count($byPlugins);
        }

        $recipe->seal();
    }

    /**
     * The copy of a plugin one panel works with.
     *
     * @param  Plugin|class-string<Plugin>  $declared
     *
     * @throws DefinitionException when the container gives something that is not a plugin
     */
    private function instance(string $panel, Plugin|string $declared, Container $container): Plugin
    {
        if ($declared instanceof Plugin) {
            return clone $declared;
        }

        $plugin = $container->make($declared);

        if (! $plugin instanceof Plugin) {
            throw new DefinitionException(
                'Panel "'.$panel.'": the container resolved '.$declared.' to '.get_debug_type($plugin).', which is not a plugin.',
            );
        }

        return clone $plugin;
    }

    /**
     * @throws DefinitionException
     */
    private function pluginId(string $panel, Plugin $plugin): string
    {
        $id = $plugin->id();

        if (strlen($id) > self::PLUGIN_ID_BYTES || preg_match(self::PLUGIN_ID, $id) !== 1) {
            throw new DefinitionException(
                'Panel "'.$panel.'": '.$plugin::class.' has the plugin id '.LayerPrecedence::describe($id).'; an id is "name" or "vendor/name" of '
                .'lowercase letters, digits, ".", "_" and "-", at most '.self::PLUGIN_ID_BYTES.' bytes.',
            );
        }

        return $id;
    }

    /**
     * The prefix `azguard/` belongs to the plugins of this package: a class outside the namespace `AzGuard\` cannot
     * take an id under it. An anonymous class is named after its interface, so it never counts as a class of the package.
     *
     * @throws PluginConflictException
     */
    private function assertIdOwned(string $panel, string $id, Plugin $plugin): void
    {
        if (! str_starts_with($id, 'azguard/')) {
            return;
        }

        if (new ReflectionClass($plugin)->isAnonymous() || ! str_starts_with($plugin::class, 'AzGuard\\')) {
            throw new PluginConflictException(
                'Panel "'.$panel.'": '.$plugin::class.' has the plugin id "'.$id.'", but the prefix "azguard/" is reserved for plugins of the package; use your own vendor name.',
            );
        }
    }
}
