<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Discovery;

use Packman\Extensions\ExtensionInspector;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Data\Settings\DefaultSettingDefinition;
use Packman\Panels\Contracts\Registry\PanelProvider as PackmanPanelProvider;

/**
 * Feeds Packman's compiled module registry from Flex's single ModuleDiscoverer
 * so both `flex:modules:compile` and `modules:compile` discover the exact same modules.
 */
final readonly class FlexPackmanModuleDiscovery implements ModuleDiscovery
{
    public function __construct(
        private ModuleDiscoverer $discoverer,
    ) {}

    /** @return list<ModuleManifest> */
    public function discover(): array
    {
        $manifests = [];
        $seen = [];

        foreach ($this->discoverer->discover() as $descriptor) {
            if (isset($seen[$descriptor->name])) {
                continue;
            }
            if (! class_exists($descriptor->class) || ! is_subclass_of($descriptor->class, ModuleDefinition::class)) {
                continue;
            }

            $module = new ($descriptor->class)();
            $manifest = $this->hydrateExtensionFacets($module, $module->manifest());
            $seen[$descriptor->name] = true;
            $manifests[] = $manifest;
        }

        return $manifests;
    }

    private function hydrateExtensionFacets(ModuleDefinition $module, ModuleManifest $manifest): ModuleManifest
    {
        $facets = ExtensionInspector::inspect($module);

        if ($manifest->tablePrefix === null && $facets->tablePrefix !== null && $facets->tablePrefix !== '') {
            $manifest->tablePrefix($facets->tablePrefix);
        }

        if ($manifest->settingsNamespace === null && $facets->settingsNamespace !== null && trim($facets->settingsNamespace) !== '') {
            $manifest->settingsNamespace($facets->settingsNamespace);
        }

        if ($manifest->settings === [] && $facets->hasDatabaseSettings && $facets->defaultSettings !== []) {
            $definitions = [];
            foreach ($facets->defaultSettings as $key => $default) {
                $definition = DefaultSettingDefinition::make($key, $default);
                if (in_array($key, $facets->sensitiveSettings, true)) {
                    $definition = $definition->sensitive();
                }
                $definitions[] = $definition;
            }
            $manifest->settings($definitions);
        }

        if ($manifest->featureFlags === [] && $facets->featureFlags !== []) {
            $manifest->featureFlags($facets->featureFlags);
        }

        if ($manifest->onEnableHook === null && $facets->onEnableHook !== null && class_exists($facets->onEnableHook)) {
            $manifest->onEnable($facets->onEnableHook);
        }

        if ($manifest->onDisableHook === null && $facets->onDisableHook !== null && class_exists($facets->onDisableHook)) {
            $manifest->onDisable($facets->onDisableHook);
        }

        if ($manifest->onPurgeHook === null && $facets->onPurgeHook !== null && class_exists($facets->onPurgeHook)) {
            $manifest->onPurge($facets->onPurgeHook);
        }

        if ($manifest->onUpgradeHook === null && $facets->onUpgradeHook !== null && class_exists($facets->onUpgradeHook)) {
            $manifest->onUpgrade($facets->onUpgradeHook);
        }

        if ($manifest->panelProviders === [] && $facets->panelProviders !== []) {
            $packmanPanels = array_values(array_filter(
                $facets->panelProviders,
                static fn (string $class): bool => is_a($class, PackmanPanelProvider::class, true),
            ));
            if ($packmanPanels !== []) {
                $manifest->panelProviders($packmanPanels);
            }
        }

        return $manifest;
    }
}
