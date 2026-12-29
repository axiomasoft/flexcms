<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Compiler;

use Packman\Attributes\Internal;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Modules\Contracts\Compiler\Extender;
use Packman\Modules\Contracts\Compiler\ManifestSectionCompiler;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Compiler\InstalledPackageVersion;
use Packman\Modules\Data\Compiler\NormalizedExtension;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Entities\EntityField;
use Packman\Modules\Data\Extenders\Api;
use Packman\Modules\Data\Extenders\Filament;
use Packman\Modules\Data\Extenders\Menu;
use Packman\Modules\Data\Extenders\Permissions;
use Packman\Modules\Data\Extenders\Routes;
use Packman\Modules\Data\Extenders\Workflow;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Exceptions\Compiler\CompilationException;

/**
 * Normalizes module manifests into canonical NormalizedExtension records and
 * serves as the single source of truth for composite extension keys across
 * normalization and replacement filtering.
 */
#[Internal]
final readonly class ExtensionNormalizer
{
    /** @param list<ManifestSectionCompiler> $sections */
    public function __construct(
        private EntityStageCompiler $entityStage = new EntityStageCompiler,
        private array $sections = [],
    ) {}

    /**
     * @param  list<ModuleManifest>  $manifests
     * @param  array<string, InstalledPackageVersion>  $versions
     * @return array{records: list<NormalizedExtension>, extenderKeys: array<int, list<string>>}
     */
    public function normalize(array $manifests, array $versions): array
    {
        $records = [];
        /** @var array<int, list<string>> $extenderKeys */
        $extenderKeys = [];

        foreach ($manifests as $manifest) {
            $ownerVersion = self::packageVersion(versions: $versions, name: $manifest->composerName)->version;

            foreach ($manifest->extenders as $extender) {
                $normalized = $this->normalizeExtender(manifest: $manifest, extender: $extender, ownerVersion: $ownerVersion);
                $extenderKeys[spl_object_id($extender)] = array_map(
                    static fn (NormalizedExtension $record): string => $record->key(),
                    $normalized,
                );
                array_push($records, ...$normalized);
            }

            foreach ($manifest->settings as $setting) {
                $records[] = new NormalizedExtension(
                    point: 'settings',
                    id: self::settingsNamespaceFor($manifest).':'.$setting->key,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: [
                        'key' => $setting->key,
                        'default' => $setting->default,
                        'workspaceScoped' => $setting->workspaceScoped,
                        'userScoped' => $setting->userScoped,
                        'sensitive' => $setting->sensitive,
                    ],
                );
            }

            foreach ($manifest->featureFlags as $flag) {
                $records[] = new NormalizedExtension(
                    point: 'feature_flags',
                    id: $flag->key,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: [
                        'default' => $flag->default,
                        'module' => $flag->module,
                        'payload' => JsonDocuments::optionalArray($flag->payload),
                    ],
                );
            }

            foreach ($manifest->listeners as $event => $listeners) {
                foreach ($listeners as $listener) {
                    $records[] = new NormalizedExtension(
                        point: 'listeners',
                        id: $manifest->composerName.':'.$event.':'.$listener,
                        owner: $manifest->composerName,
                        ownerVersion: $ownerVersion,
                        payload: ['event' => $event, 'listener' => $listener],
                    );
                }
            }
        }

        return [
            'records' => $records,
            'extenderKeys' => $extenderKeys,
        ];
    }

    public function sectionFor(string $mode): ManifestSectionCompiler
    {
        foreach ($this->sections as $section) {
            if ($section->mode() === $mode) {
                return $section;
            }
        }

        throw new CompilationException('No compiler for API declaration mode: '.$mode);
    }

    public static function settingsNamespaceFor(ModuleManifest $manifest): string
    {
        return $manifest->settingsNamespace ?? $manifest->tablePrefix
            ?? throw CompilationException::tablePrefixInvariantBypassed($manifest->composerName);
    }

    /**
     * @param  array<string, InstalledPackageVersion>  $versions
     */
    public static function packageVersion(array $versions, string $name): InstalledPackageVersion
    {
        return $versions[$name] ?? new InstalledPackageVersion(name: $name, version: '0.0.0', reference: null);
    }

    public static function entityKey(string $handle): string
    {
        return 'entity'."\0".$handle;
    }

    public static function entityFieldKey(string $entityHandle, string $fieldHandle): string
    {
        return 'entity_field'."\0".$entityHandle.'.'.$fieldHandle;
    }

    public static function permissionsKey(string $panel, string $entity): string
    {
        return 'permissions'."\0".$panel.':'.$entity;
    }

    public static function filamentKey(string $owner, string $panel, string $kind, string $subject): string
    {
        return 'filament'."\0".$owner.':'.$panel.':'.$kind.':'.$subject;
    }

    public static function menuKey(string $panel, string $handle): string
    {
        return 'menu'."\0".$panel.':'.$handle;
    }

    public static function routesKey(string $owner, string $kind, string $file, ?string $routePrefix): string
    {
        $basename = basename(str_replace('\\', '/', $file));

        return 'routes'."\0".$owner.':'.$kind.':'.$basename.':'.($routePrefix ?? '');
    }

    public static function workflowStepKey(string $stepClass): string
    {
        return 'workflow.step'."\0".$stepClass;
    }

    public static function workflowTriggerKey(string $owner, ?string $entityHandle, string $event): string
    {
        return 'workflow.trigger'."\0".$owner.':'.($entityHandle ?? '').':'.$event;
    }

    public static function settingKey(string $namespace, string $key): string
    {
        return 'settings'."\0".$namespace.':'.$key;
    }

    public static function featureFlagKey(string $key): string
    {
        return 'feature_flags'."\0".$key;
    }

    public static function listenerKey(string $module, string $event, string $listener): string
    {
        return 'listeners'."\0".$module.':'.$event.':'.$listener;
    }

    /**
     * @return list<NormalizedExtension>
     */
    private function normalizeExtender(ModuleManifest $manifest, Extender $extender, string $ownerVersion): array
    {
        if ($extender instanceof Entity) {
            $handle = $this->entityStage->resolvedHandle(manifest: $manifest, extender: $extender);
            $fields = $extender->fieldDefinitions ?? $this->entityStage->introspectCasts($extender->model);
            $records = [
                new NormalizedExtension(
                    point: 'entity',
                    id: $handle,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: [
                        'model' => $extender->model,
                        'table' => $extender->table,
                        'capabilities' => array_column($this->entityStage->capabilitiesFor($extender), 'value'),
                    ],
                ),
            ];

            foreach ($fields as $field) {
                $records[] = new NormalizedExtension(
                    point: 'entity_field',
                    id: $handle.'.'.$field->handle,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: $field->toArray(),
                );
            }

            return $records;
        }

        if ($extender instanceof EntityField) {
            return [
                new NormalizedExtension(
                    point: 'entity_field',
                    id: $extender->entityHandle.'.'.$extender->fieldHandle,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: CompiledRegistry::extenderToArray($extender),
                ),
            ];
        }

        if ($extender instanceof Permissions) {
            return [
                new NormalizedExtension(
                    point: 'permissions',
                    id: $extender->panel.':'.$extender->entity,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: ['actions' => $extender->actions, 'scopeable' => $extender->isScopeable],
                ),
            ];
        }

        if ($extender instanceof Api) {
            return $this->normalizeApi(manifest: $manifest, api: $extender, ownerVersion: $ownerVersion);
        }

        if ($extender instanceof Filament) {
            $records = [];

            foreach ($extender->classes as $class) {
                $subject = $extender->kind === 'tab' ? ($extender->entityHandle ?? $class) : $class;
                $records[] = new NormalizedExtension(
                    point: 'filament',
                    id: $manifest->composerName.':'.$extender->panel.':'.$extender->kind.':'.$subject,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: ['class' => $class, 'entityHandle' => $extender->entityHandle],
                );
            }

            return $records;
        }

        if ($extender instanceof Menu) {
            return [
                new NormalizedExtension(
                    point: 'menu',
                    id: $extender->panel.':'.$extender->handle,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: ['label' => $extender->label, 'route' => $extender->routeName],
                    after: $extender->afterHandle,
                ),
            ];
        }

        if ($extender instanceof Routes) {
            $file = basename(str_replace('\\', '/', $extender->file));

            return [
                new NormalizedExtension(
                    point: 'routes',
                    id: $manifest->composerName.':'.$extender->kind.':'.$file.':'.($extender->routePrefix ?? ''),
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: ['file' => $file, 'middlewares' => $extender->middlewares],
                ),
            ];
        }

        if ($extender instanceof Workflow) {
            if ($extender->kind === 'stepType') {
                return [
                    new NormalizedExtension(
                        point: 'workflow.step',
                        id: (string) $extender->stepClass,
                        owner: $manifest->composerName,
                        ownerVersion: $ownerVersion,
                        payload: [],
                    ),
                ];
            }

            $records = [];

            foreach ($extender->eventNames as $event) {
                $records[] = new NormalizedExtension(
                    point: 'workflow.trigger',
                    id: $manifest->composerName.':'.($extender->entityHandle ?? '').':'.$event,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: ['event' => $event],
                );
            }

            return $records;
        }

        return [];
    }

    /**
     * @return list<NormalizedExtension>
     */
    private function normalizeApi(ModuleManifest $manifest, Api $api, string $ownerVersion): array
    {
        if (! in_array($api->mode, ['entity', 'extendResource'], true)) {
            return $this->sectionFor($api->mode)->normalize(manifest: $manifest, api: $api, ownerVersion: $ownerVersion);
        }

        return [
            new NormalizedExtension(
                point: 'api.resource',
                id: $manifest->composerName.':'.$api->mode.':'.$api->entityHandle,
                owner: $manifest->composerName,
                ownerVersion: $ownerVersion,
                payload: ['mode' => $api->mode],
            ),
        ];
    }
}
