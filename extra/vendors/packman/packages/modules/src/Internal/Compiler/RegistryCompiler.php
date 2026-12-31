<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Compiler;

use Packman\Attributes\Internal;
use Packman\Features\Data\FeatureFlagDefinition;
use Packman\Modules\Contracts\Compiler\Extender;
use Packman\Modules\Contracts\Compiler\FieldCastRegistry;
use Packman\Modules\Contracts\Compiler\ManifestSectionCompiler;
use Packman\Modules\Contracts\Compiler\ModuleCompilation;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Compiler\CompiledSettingDefault;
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

/**
 * Applies the closed 8-extender set to a set of manifests in a fixed,
 * deterministic pipeline: Entity → EntityField → Permissions → Api →
 * Filament → Menu → Routes → Workflow. Output is an in-memory
 * CompiledRegistry — atomic file write and hot-path reads belong to
 * ModuleRegistry, not here.
 *
 * @internal spec: B-10 §4.2/§5.2, P1.5
 */
#[Internal]
final readonly class RegistryCompiler implements ModuleCompilation
{
    /** @var list<ManifestSectionCompiler> */
    private array $sections;

    private EntityStageCompiler $entityStage;

    private ExtensionNormalizer $normalizer;

    private ExtensionOrdering $ordering;

    private CompiledSliceFilter $filter;

    /** @param iterable<ManifestSectionCompiler> $sections */
    public function __construct(
        private CompilationValidator $validator = new CompilationValidator,
        FieldCastRegistry $casts = new FieldCastMap,
        iterable $sections = [],
        private ?string $installedJsonPath = null,
        private string $compilerPackage = 'axiomasoft/packman-modules',
    ) {
        $collected = [];
        foreach ($sections as $section) {
            $collected[] = $section;
        }
        $this->sections = $collected;
        $this->entityStage = new EntityStageCompiler(validator: $this->validator, casts: $casts);
        $this->normalizer = new ExtensionNormalizer(entityStage: $this->entityStage, sections: $this->sections);
        $this->ordering = new ExtensionOrdering;
        $this->filter = new CompiledSliceFilter;
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @param  list<string>|null  $installedPackages  composer names known installed beyond
     *                                                $manifests. Defaults to a real read of
     *                                                `vendor/composer/installed.json` ({@see
     *                                                InstalledPackages}) — pass an explicit list in
     *                                                tests/testbench to avoid depending on the host's
     *                                                installed.json contents.
     * @param  (callable(class-string): void)|null  $onStage  observes each {@see PipelineStages}
     *                                                        entry as its stage starts, in the order
     *                                                        actually executed — test seam for
     *                                                        pipeline determinism.
     * @param  array<string, InstalledPackageVersion>|null  $installedVersions  Explicit
     *                                                                          metadata for contract fixtures.
     *
     * @internal spec: AC-2, AC-18
     */
    public function compile(array $manifests, ?array $installedPackages = null, ?callable $onStage = null, ?array $installedVersions = null): CompiledRegistry
    {
        $versions = $installedVersions ?? InstalledPackages::discoverVersions($this->installedJsonPath);
        $this->validator->validateRequiredFields($manifests);
        $this->validator->validateExtenderSet($manifests);
        $this->validator->validateTablePrefixes($manifests);
        $this->validator->validateRequires(manifests: $manifests, installedPackages: $installedPackages ?? array_keys($versions));
        $this->validator->validateDependencyGraph($manifests);

        usort($manifests, static fn (ModuleManifest $left, ModuleManifest $right): int => $left->composerName <=> $right->composerName);

        ['records' => $normalized, 'extenderKeys' => $extenderKeys] = $this->normalizer->normalize(manifests: $manifests, versions: $versions);
        $this->validator->validateNormalizedIdentities($normalized);
        $applied = $this->validator->applyReplacements(records: $normalized, manifests: $manifests);
        $this->validator->validateMenuOrder($applied['effective']);
        $effective = $this->ordering->order($applied['effective']);
        $removed = $this->filter->removedKeys(all: $normalized, effective: $effective);

        $entities = [];
        $entityFields = [];
        $permissions = [];
        $api = [];
        /** @var array<int, list<string>> $apiKeys */
        $apiKeys = [];
        $filament = [];
        $menu = [];
        $routes = [];
        $workflow = [];

        foreach (PipelineStages::ORDER as $stage) {
            if ($onStage !== null) {
                $onStage($stage);
            }

            match ($stage) {
                Entity::class => $entities = $this->entityStage->applyEntities($manifests),
                EntityField::class => $entityFields = $this->entityStage->applyEntityFields(manifests: $manifests, entities: $entities),
                Permissions::class => $permissions = $this->collectPermissions($manifests),
                Api::class => ['items' => $api, 'keys' => $apiKeys] = $this->collectApi($manifests, $extenderKeys),
                Filament::class => $filament = $this->collectFilament($manifests),
                Menu::class => $menu = $this->collectMenu($manifests),
                Routes::class => $routes = $this->collectRoutes($manifests),
                Workflow::class => $workflow = $this->collectWorkflow($manifests),
            };
        }

        $compiler = $this->compilerIdentity($versions);
        $modules = array_map(
            static fn (ModuleManifest $manifest): array => ExtensionNormalizer::packageVersion(versions: $versions, name: $manifest->composerName)->canonical(),
            $manifests,
        );
        $extensions = array_map(static fn (NormalizedExtension $record): array => $record->canonical(), $effective);

        return new CompiledRegistry(
            entities: $this->filter->filterEntities(entities: $entities, removed: $removed),
            entityFields: $this->filter->detachEntityFields($this->filter->filterEntityFields(fields: $entityFields, removed: $removed)),
            permissions: $this->filter->detachExtenders(class: Permissions::class, items: $this->filter->filterPermissions(permissions: $permissions, removed: $removed)),
            api: $this->filter->detachExtenders(class: Api::class, items: $this->filter->filterApi(api: $api, apiKeys: $apiKeys, removed: $removed)),
            filament: $this->filter->detachExtenders(class: Filament::class, items: $this->filter->filterFilament(filament: $filament, manifests: $manifests, removed: $removed)),
            menu: $this->filter->detachExtenders(class: Menu::class, items: $this->ordering->orderCompiledMenus(menu: $this->filter->filterMenus(menu: $menu, removed: $removed), effective: $effective)),
            routes: $this->filter->detachExtenders(class: Routes::class, items: $this->filter->filterRoutes(routes: $routes, manifests: $manifests, removed: $removed)),
            workflow: $this->filter->detachExtenders(class: Workflow::class, items: $this->filter->filterWorkflow(workflow: $workflow, manifests: $manifests, removed: $removed)),
            settings: $this->filter->filterSettings(settings: $this->collectSettings($manifests), removed: $removed),
            featureFlags: $this->filter->filterFeatureFlags(flags: $this->collectFeatureFlags($manifests), removed: $removed),
            listeners: $this->filter->filterListeners(listeners: array_column(array_map(static fn (ModuleManifest $manifest): array => [
                'module' => $manifest->composerName, 'listeners' => $manifest->listeners,
            ], $manifests), 'listeners', 'module'), removed: $removed),
            compiler: $compiler,
            modules: $modules,
            extensions: $extensions,
            replacements: $applied['replacements'],
        );
    }

    /**
     * `ModuleManifest::$settings`/`$featureFlags` are plain manifest properties,
     * not entries in the closed 8-extender pipeline — they never reached
     * the compiled file before this — collected here directly, outside
     * {@see PipelineStages::ORDER}.
     *
     * @param  list<ModuleManifest>  $manifests
     * @return list<CompiledSettingDefault>
     *
     * @internal spec: P1.25, A68
     */
    private function collectSettings(array $manifests): array
    {
        $settings = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->settings as $default) {
                $settings[] = new CompiledSettingDefault(namespace: ExtensionNormalizer::settingsNamespaceFor($manifest), definition: $default);
            }
        }

        return $settings;
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @return list<FeatureFlagDefinition>
     */
    private function collectFeatureFlags(array $manifests): array
    {
        $flags = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->featureFlags as $flag) {
                $flags[] = $flag;
            }
        }

        return $flags;
    }

    /**
     * @template T of Extender
     *
     * @param  list<ModuleManifest>  $manifests
     * @param  class-string<T>  $extenderClass
     * @return list<T>
     */
    private function collect(array $manifests, string $extenderClass): array
    {
        $result = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->extenders as $extender) {
                if ($extender instanceof $extenderClass) {
                    $result[] = $extender;
                }
            }
        }

        return $result;
    }

    /**
     * Concretely-typed wrappers around {@see collect()} (one per remaining
     * extender kind, PipelineStages::ORDER slots 3–8). Template inference on
     * a direct `collect($manifests, X::class)` call loses T when the call
     * site sits inside a `match` arm; a named method with its own concrete
     * `@return` gives the match arm a type PHPStan doesn't have to re-derive.
     *
     * @param  list<ModuleManifest>  $manifests
     * @return list<Permissions>
     */
    private function collectPermissions(array $manifests): array
    {
        return $this->collect(manifests: $manifests, extenderClass: Permissions::class);
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @param  array<int, list<string>>  $extenderKeys
     * @return array{items: list<Api>, keys: array<int, list<string>>}
     */
    private function collectApi(array $manifests, array $extenderKeys): array
    {
        $result = [];
        /** @var array<int, list<string>> $apiKeys */
        $apiKeys = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->extenders as $extender) {
                if (! $extender instanceof Api) {
                    continue;
                }

                $api = clone $extender;
                $api->declaringModule = $manifest->composerName;
                $apiKeys[spl_object_id($api)] = $extenderKeys[spl_object_id($extender)] ?? [];
                $result[] = $api;
            }
        }

        foreach ($result as $api) {
            if (! in_array($api->mode, ['entity', 'extendResource'], true)) {
                $this->normalizer->sectionFor($api->mode);
            }
        }

        $sections = $this->sections;
        usort($sections, static fn (ManifestSectionCompiler $a, ManifestSectionCompiler $b): int => $a->phase() <=> $b->phase());

        foreach ($sections as $section) {
            $section->compile(array_values(array_filter($result, static fn (Api $api): bool => $api->mode === $section->mode())), $result);
        }

        return [
            'items' => $result,
            'keys' => $apiKeys,
        ];
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @return list<Filament>
     */
    private function collectFilament(array $manifests): array
    {
        return $this->collect(manifests: $manifests, extenderClass: Filament::class);
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @return list<Menu>
     */
    private function collectMenu(array $manifests): array
    {
        return $this->collect(manifests: $manifests, extenderClass: Menu::class);
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @return list<Routes>
     */
    private function collectRoutes(array $manifests): array
    {
        return $this->collect(manifests: $manifests, extenderClass: Routes::class);
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @return list<Workflow>
     */
    private function collectWorkflow(array $manifests): array
    {
        return $this->collect(manifests: $manifests, extenderClass: Workflow::class);
    }

    /**
     * @param  array<string, InstalledPackageVersion>  $versions
     * @return array{package: string, version: string, reference: ?string}
     */
    private function compilerIdentity(array $versions): array
    {
        $compiler = ExtensionNormalizer::packageVersion(versions: $versions, name: $this->compilerPackage);

        return [
            'package' => $compiler->name,
            'version' => $compiler->version,
            'reference' => $compiler->reference,
        ];
    }
}
