<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Compiler;

use Packman\Attributes\Internal;
use Packman\Features\Data\FeatureFlagDefinition;
use Packman\Modules\Contracts\Compiler\Extender;
use Packman\Modules\Data\Compiler\CompiledEntityField;
use Packman\Modules\Data\Compiler\CompiledSettingDefault;
use Packman\Modules\Data\Compiler\NormalizedExtension;
use Packman\Modules\Data\Entities\EntityDefinition;
use Packman\Modules\Data\Extenders\Api;
use Packman\Modules\Data\Extenders\Filament;
use Packman\Modules\Data\Extenders\Menu;
use Packman\Modules\Data\Extenders\Permissions;
use Packman\Modules\Data\Extenders\Routes;
use Packman\Modules\Data\Extenders\Workflow;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

/**
 * Filters compiled slices against replacement-removed normalized keys and
 * detaches compiled extenders so cached registry output holds clean copies.
 */
#[Internal]
final readonly class CompiledSliceFilter
{
    /**
     * @param  list<NormalizedExtension>  $all
     * @param  list<NormalizedExtension>  $effective
     * @return array<string, true>
     */
    public function removedKeys(array $all, array $effective): array
    {
        $kept = [];

        foreach ($effective as $record) {
            $kept[$record->key()] = true;
        }

        $removed = [];

        foreach ($all as $record) {
            if (! isset($kept[$record->key()])) {
                $removed[$record->key()] = true;
            }
        }

        return $removed;
    }

    /**
     * @param  array<string, EntityDefinition>  $entities
     * @param  array<string, true>  $removed
     * @return array<string, EntityDefinition>
     */
    public function filterEntities(array $entities, array $removed): array
    {
        $filtered = array_filter(
            $entities,
            static fn (EntityDefinition $entity): bool => ! isset($removed[ExtensionNormalizer::entityKey($entity->handle)]),
        );
        ksort($filtered);

        return $filtered;
    }

    /**
     * @param  list<CompiledEntityField>  $fields
     * @param  array<string, true>  $removed
     * @return list<CompiledEntityField>
     */
    public function filterEntityFields(array $fields, array $removed): array
    {
        return array_values(array_filter(
            $fields,
            static fn (CompiledEntityField $field): bool => ! isset($removed[ExtensionNormalizer::entityFieldKey($field->extender->entityHandle, $field->extender->fieldHandle)]),
        ));
    }

    /**
     * @param  list<Permissions>  $permissions
     * @param  array<string, true>  $removed
     * @return list<Permissions>
     */
    public function filterPermissions(array $permissions, array $removed): array
    {
        return array_values(array_filter(
            $permissions,
            static fn (Permissions $item): bool => ! isset($removed[ExtensionNormalizer::permissionsKey($item->panel, $item->entity)]),
        ));
    }

    /**
     * @param  list<Api>  $api
     * @param  array<int, list<string>>  $apiKeys
     * @param  array<string, true>  $removed
     * @return list<Api>
     */
    public function filterApi(array $api, array $apiKeys, array $removed): array
    {
        return array_values(array_filter($api, static function (Api $item) use ($apiKeys, $removed): bool {
            $keys = $apiKeys[spl_object_id($item)] ?? [];

            if ($keys === []) {
                return true;
            }

            return array_any($keys, static fn (string $key): bool => ! isset($removed[$key]));
        }));
    }

    /**
     * @param  list<Filament>  $filament
     * @param  list<ModuleManifest>  $manifests
     * @param  array<string, true>  $removed
     * @return list<Filament>
     */
    public function filterFilament(array $filament, array $manifests, array $removed): array
    {
        $owners = $this->extenderOwners(manifests: $manifests, class: Filament::class);

        return array_values(array_filter($filament, static function (Filament $item) use ($removed, $owners): bool {
            $owner = $owners[spl_object_id($item)] ?? '';

            foreach ($item->classes as $class) {
                $subject = $item->kind === 'tab' ? ($item->entityHandle ?? $class) : $class;

                if (! isset($removed[ExtensionNormalizer::filamentKey($owner, $item->panel, $item->kind, $subject)])) {
                    return true;
                }
            }

            return $item->classes === [];
        }));
    }

    /**
     * @param  list<Menu>  $menu
     * @param  array<string, true>  $removed
     * @return list<Menu>
     */
    public function filterMenus(array $menu, array $removed): array
    {
        return array_values(array_filter(
            $menu,
            static fn (Menu $item): bool => ! isset($removed[ExtensionNormalizer::menuKey($item->panel, $item->handle)]),
        ));
    }

    /**
     * @param  list<Routes>  $routes
     * @param  list<ModuleManifest>  $manifests
     * @param  array<string, true>  $removed
     * @return list<Routes>
     */
    public function filterRoutes(array $routes, array $manifests, array $removed): array
    {
        $owners = $this->extenderOwners(manifests: $manifests, class: Routes::class);

        return array_values(array_filter($routes, static function (Routes $item) use ($removed, $owners): bool {
            $owner = $owners[spl_object_id($item)] ?? '';

            return ! isset($removed[ExtensionNormalizer::routesKey($owner, $item->kind, $item->file, $item->routePrefix)]);
        }));
    }

    /**
     * @param  list<Workflow>  $workflow
     * @param  list<ModuleManifest>  $manifests
     * @param  array<string, true>  $removed
     * @return list<Workflow>
     */
    public function filterWorkflow(array $workflow, array $manifests, array $removed): array
    {
        $owners = $this->extenderOwners(manifests: $manifests, class: Workflow::class);

        return array_values(array_filter($workflow, static function (Workflow $item) use ($removed, $owners): bool {
            $owner = $owners[spl_object_id($item)] ?? '';

            if ($item->kind === 'stepType') {
                return ! isset($removed[ExtensionNormalizer::workflowStepKey((string) $item->stepClass)]);
            }

            foreach ($item->eventNames as $event) {
                if (! isset($removed[ExtensionNormalizer::workflowTriggerKey($owner, $item->entityHandle, $event)])) {
                    return true;
                }
            }

            return $item->eventNames === [];
        }));
    }

    /**
     * @param  list<CompiledSettingDefault>  $settings
     * @param  array<string, true>  $removed
     * @return list<CompiledSettingDefault>
     */
    public function filterSettings(array $settings, array $removed): array
    {
        return array_values(array_filter(
            $settings,
            static fn (CompiledSettingDefault $setting): bool => ! isset($removed[ExtensionNormalizer::settingKey($setting->namespace, $setting->definition->key)]),
        ));
    }

    /**
     * @param  list<FeatureFlagDefinition>  $flags
     * @param  array<string, true>  $removed
     * @return list<FeatureFlagDefinition>
     */
    public function filterFeatureFlags(array $flags, array $removed): array
    {
        return array_values(array_filter(
            $flags,
            static fn (FeatureFlagDefinition $flag): bool => ! isset($removed[ExtensionNormalizer::featureFlagKey($flag->key)]),
        ));
    }

    /**
     * @param  array<string, array<class-string, list<class-string>>>  $listeners
     * @param  array<string, true>  $removed
     * @return array<string, array<class-string, list<class-string>>>
     */
    public function filterListeners(array $listeners, array $removed): array
    {
        $filtered = [];

        foreach ($listeners as $module => $events) {
            foreach ($events as $event => $handlers) {
                $kept = array_values(array_filter(
                    $handlers,
                    static fn (string $handler): bool => ! isset($removed[ExtensionNormalizer::listenerKey($module, $event, $handler)]),
                ));

                if ($kept !== []) {
                    $filtered[$module][$event] = $kept;
                }
            }
        }

        ksort($filtered);

        return $filtered;
    }

    /**
     * @param  list<CompiledEntityField>  $fields
     * @return list<CompiledEntityField>
     */
    public function detachEntityFields(array $fields): array
    {
        return array_map(
            static fn (CompiledEntityField $field): CompiledEntityField => new CompiledEntityField(
                extender: clone $field->extender,
                declaringModule: $field->declaringModule,
                sleeping: $field->sleeping,
            ),
            $fields,
        );
    }

    /**
     * @template T of Extender
     *
     * @param  class-string<T>  $class
     * @param  list<T>  $items
     * @return list<T>
     */
    public function detachExtenders(string $class, array $items): array
    {
        return array_map(
            static fn (Extender $item): Extender => clone $item,
            $items,
        );
    }

    /**
     * @template T of Extender
     *
     * @param  list<ModuleManifest>  $manifests
     * @param  class-string<T>  $class
     * @return array<int, string>
     */
    private function extenderOwners(array $manifests, string $class): array
    {
        $owners = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->extenders as $extender) {
                if ($extender instanceof $class) {
                    $owners[spl_object_id($extender)] = $manifest->composerName;
                }
            }
        }

        return $owners;
    }
}
