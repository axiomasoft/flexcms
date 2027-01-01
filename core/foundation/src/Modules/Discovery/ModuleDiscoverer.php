<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Discovery;

use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Modules\Contracts\WithBlocks;
use Flex\Foundation\Modules\Contracts\WithBlueprints;
use Flex\Foundation\Modules\Contracts\WithCompileTimeDiscovery;
use Flex\Foundation\Modules\Contracts\WithEvents;
use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Flex\Foundation\Modules\Contracts\WithPublicationPolicies;
use Flex\Foundation\Modules\Contracts\WithRoutes;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Sdk\Placements\WithPlacements;
use Packman\Extensions\Contracts\Composition\WithCapabilities;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\Contracts\Configuration\WithDatabaseSettings;
use Packman\Extensions\Contracts\Persistence\WithDatabaseRegistration;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Extensions\Contracts\Runtime\WithFeatureFlags;
use Packman\Extensions\Contracts\Runtime\WithLifecycleHooks;
use Packman\Extensions\Contracts\Runtime\WithUpgradeHook;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use ReflectionClass;

/**
 * Offline module discoverer scanning sources strictly in order:
 * core -> official -> studio -> marketplace. Never touches the database.
 */
final readonly class ModuleDiscoverer
{
    /** @var list<class-string> */
    private const array KNOWN_FACETS = [
        // 11 Packman facets
        WithCapabilities::class,
        WithPanels::class,
        WithSlots::class,
        WithConfiguration::class,
        WithDatabaseSettings::class,
        WithDatabaseRegistration::class,
        WithSchema::class,
        WithDiagnostics::class,
        WithFeatureFlags::class,
        WithLifecycleHooks::class,
        WithUpgradeHook::class,
        // 8 CoreX platform facets
        WithPermissions::class,
        WithRoutes::class,
        WithOperations::class,
        WithEvents::class,
        WithCompileTimeDiscovery::class,
        WithBlocks::class,
        WithBlueprints::class,
        WithPublicationPolicies::class,
    ];

    public function __construct(
        private ?string $installedJsonPath = null,
        private ?string $basePath = null,
    ) {}

    /**
     * @param  array<string, list<ModuleDefinition|class-string<ModuleDefinition>|ModuleDescriptor>>  $sources
     * @return list<ModuleDescriptor>
     */
    public function discover(array $sources = []): array
    {
        /** @var list<ModuleDescriptor> $discovered */
        $discovered = [];

        foreach (DiscoverySource::ordered() as $source) {
            $entries = $sources[$source->value] ?? [];
            foreach ($entries as $entry) {
                $discovered[] = $this->normalizeEntry($entry, $source);
            }
        }

        if ($sources === []) {
            $seenNames = [];
            if ($this->installedJsonPath !== null && is_file($this->installedJsonPath)) {
                foreach ($this->discoverFromInstalledJson($this->installedJsonPath) as $descriptor) {
                    $seenNames[$descriptor->name] = true;
                    $discovered[] = $descriptor;
                }
            }
            if ($this->basePath !== null) {
                foreach ($this->discoverFromLocalPackages($this->basePath, $seenNames) as $descriptor) {
                    $discovered[] = $descriptor;
                }
            }
        }

        usort($discovered, static function (ModuleDescriptor $a, ModuleDescriptor $b): int {
            $bySource = $a->source->precedence() <=> $b->source->precedence();

            return $bySource !== 0 ? $bySource : strcmp($a->name, $b->name);
        });

        return $discovered;
    }

    /**
     * Extracts a scalar-safe ModuleDescriptor from a Packman ModuleDefinition instance.
     */
    public function fromDefinition(ModuleDefinition $definition, DiscoverySource $source, string $version = '2.0.0'): ModuleDescriptor
    {
        $manifest = $definition->manifest();
        $class = $definition::class;

        $requires = [];
        foreach ($manifest->requires as $dependency) {
            $requires[$dependency->package] = $dependency->constraint;
        }
        $suggests = [];
        foreach ($manifest->suggests as $dependency) {
            $suggests[$dependency->package] = $dependency->constraint;
        }

        $facets = [];
        foreach (self::KNOWN_FACETS as $facet) {
            if ($definition instanceof $facet) {
                $facets[] = $facet;
            }
        }

        $permissions = [];
        if ($definition instanceof WithPermissions) {
            foreach ($definition->permissions() as $permission) {
                $permissions[] = is_string($permission) ? $permission : $permission['key'];
            }
        }

        $routes = [];
        if ($definition instanceof WithRoutes) {
            foreach ($definition->routes() as $route) {
                $routes[] = $route;
            }
        }

        $operationIds = [];
        $rawOperations = [];
        if ($definition instanceof WithOperations) {
            foreach ($definition->operations() as $operation) {
                $operationIds[] = $operation['operationId'];
                $handlerClass = $operation['handler'];
                if (class_exists($handlerClass)) {
                    $attrs = (new ReflectionClass($handlerClass))->getAttributes(Operation::class);
                    if ($attrs !== []) {
                        $attr = $attrs[0]->newInstance();
                        $rawOperations[] = [
                            'module' => $manifest->composerName,
                            'id' => $attr->id,
                            'version' => $attr->version,
                            'method' => $attr->method,
                            'path' => $attr->path,
                            'ability' => $attr->ability,
                            'handler' => $handlerClass,
                            'mode' => $attr->mode,
                            'idempotency' => $attr->idempotency,
                            'successStatus' => $attr->successStatus,
                            'inputSchema' => $attr->inputSchema,
                            'outputSchema' => $attr->outputSchema,
                            'inputRules' => $attr->inputRules,
                            'effectMode' => $attr->effectMode,
                            'requiredScopes' => $attr->requiredScopes,
                            'readFields' => $attr->readFields,
                            'writeFields' => $attr->writeFields,
                            'mcp' => $attr->mcp,
                            'mcpCategory' => $attr->mcpCategory,
                            'description' => $attr->description,
                            'readOnlyHint' => $attr->readOnlyHint,
                            'destructiveHint' => $attr->destructiveHint,
                            'idempotentHint' => $attr->idempotentHint,
                            'openWorldHint' => $attr->openWorldHint,
                            'requiresElicitation' => $attr->requiresElicitation,
                        ];
                    }
                }
            }
        }

        $events = [];
        if ($definition instanceof WithEvents) {
            $events = $definition->events();
        }

        $discoverableClasses = [];
        if ($definition instanceof WithCompileTimeDiscovery) {
            $discoverableClasses = $definition->discoverableClasses();
        }

        $blocks = [];
        if ($definition instanceof WithBlocks) {
            foreach ($definition->blocks() as $block) {
                $blocks[] = is_string($block) ? $block : $block['key'];
            }
        }

        $blueprints = [];
        if ($definition instanceof WithBlueprints) {
            $blueprints = $definition->blueprints();
        }

        $publicationPolicies = [];
        if ($definition instanceof WithPublicationPolicies) {
            $publicationPolicies = $definition->publicationPolicies();
        }

        $definedSlots = [];
        $slotContributions = [];
        if ($definition instanceof WithSlots) {
            $definedSlots = $definition->definedSlots();
            $slotContributions = $definition->slotContributions();
        }

        $tablePrefix = $manifest->tablePrefix;
        $tables = [];

        $schemaSets = [];
        if ($definition instanceof WithSchema) {
            foreach ($definition->schemaSetProviders() as $providerClass) {
                if (is_a($providerClass, SchemaSetProvider::class, true)) {
                    $provider = new $providerClass;
                    foreach ($provider->sets() as $set) {
                        $schemaSets[] = $set->id();
                    }
                }
            }
        }

        $extenders = [];
        foreach ($manifest->extenders as $extender) {
            $extenders[] = [
                'class' => $extender::class,
                'module' => $manifest->composerName,
            ];
        }

        $rawMetadata = [];
        if ($rawOperations !== []) {
            $rawMetadata['operations'] = $rawOperations;
        }
        if ($definition instanceof WithPanels) {
            $rawMetadata['panelProviders'] = $definition->panelProviders();
        }
        if ($definition instanceof WithPlacements) {
            $rawPlacements = [];
            foreach ($definition->placements() as $placement) {
                $rawPlacements[] = [
                    'placementId' => $placement->placementId,
                    'appSlug' => $placement->appSlug,
                    'slot' => $placement->slot->value,
                    'surfaceMode' => $placement->surfaceMode->value,
                    'title' => $placement->title,
                    'entrypoint' => $placement->entrypoint,
                    'requiredAppSlot' => $placement->requiredAppSlot,
                    'requiredPermission' => $placement->requiredPermission,
                    'targetEntityTypes' => $placement->targetEntityTypes,
                    'sortOrder' => $placement->sortOrder,
                ];
            }
            if ($rawPlacements !== []) {
                $rawMetadata['placements'] = $rawPlacements;
            }
        }

        return new ModuleDescriptor(
            name: $manifest->composerName,
            class: $class,
            source: $source,
            version: $version,
            tablePrefix: $tablePrefix,
            schemaSets: $schemaSets,
            requires: $requires,
            suggests: $suggests,
            permissions: $permissions,
            routes: $routes,
            blocks: $blocks,
            operationIds: $operationIds,
            blueprints: $blueprints,
            publicationPolicies: $publicationPolicies,
            events: $events,
            discoverableClasses: $discoverableClasses,
            definedSlots: $definedSlots,
            slotContributions: $slotContributions,
            tables: $tables,
            facets: $facets,
            extenders: $extenders,
            rawMetadata: $rawMetadata,
        );
    }

    /**
     * @param  ModuleDefinition|class-string<ModuleDefinition>|ModuleDescriptor  $entry
     */
    private function normalizeEntry(ModuleDefinition|string|ModuleDescriptor $entry, DiscoverySource $source): ModuleDescriptor
    {
        if ($entry instanceof ModuleDescriptor) {
            return $entry;
        }
        if ($entry instanceof ModuleDefinition) {
            return $this->fromDefinition($entry, $source);
        }

        return $this->fromDefinition(new $entry, $source);
    }

    /** @return list<ModuleDescriptor> */
    private function discoverFromInstalledJson(string $installedJsonPath): array
    {
        $raw = file_get_contents($installedJsonPath);
        if ($raw === false) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $packages = isset($decoded['packages']) && is_array($decoded['packages']) ? $decoded['packages'] : $decoded;
        $descriptors = [];

        foreach ($packages as $package) {
            if (! is_array($package)) {
                continue;
            }
            $name = isset($package['name']) && is_string($package['name']) ? $package['name'] : '';
            if ($name === '') {
                continue;
            }
            $version = isset($package['version']) && is_string($package['version']) ? $package['version'] : '0.0.0';
            $extra = isset($package['extra']) && is_array($package['extra']) ? $package['extra'] : [];

            $moduleClass = $this->extractModuleClass($extra);
            if ($moduleClass === null) {
                continue;
            }
            $source = $this->classifySource($name, $extra);

            if (class_exists($moduleClass) && is_a($moduleClass, ModuleDefinition::class, true)) {
                $descriptors[] = $this->fromDefinition(new $moduleClass, $source, $version);
            }
        }

        return $descriptors;
    }

    /**
     * @param  array<string, true>  $seenNames
     * @return list<ModuleDescriptor>
     */
    private function discoverFromLocalPackages(string $basePath, array &$seenNames): array
    {
        $descriptors = [];
        foreach (['core', 'packages'] as $group) {
            $files = glob(rtrim($basePath, '/').'/'.$group.'/*/composer.json');
            if ($files === false) {
                continue;
            }
            sort($files, SORT_STRING);
            foreach ($files as $composerJsonPath) {
                if (! is_file($composerJsonPath)) {
                    continue;
                }
                $raw = file_get_contents($composerJsonPath);
                if ($raw === false) {
                    continue;
                }
                $package = json_decode($raw, true);
                if (! is_array($package)) {
                    continue;
                }
                $name = isset($package['name']) && is_string($package['name']) ? $package['name'] : '';
                if ($name === '' || isset($seenNames[$name])) {
                    continue;
                }
                $version = isset($package['version']) && is_string($package['version']) ? $package['version'] : '2.0.0';
                $extra = isset($package['extra']) && is_array($package['extra']) ? $package['extra'] : [];
                $moduleClass = $this->extractModuleClass($extra);
                if ($moduleClass === null) {
                    continue;
                }
                $source = $this->classifySource($name, $extra);
                if (class_exists($moduleClass) && is_a($moduleClass, ModuleDefinition::class, true)) {
                    $seenNames[$name] = true;
                    $descriptors[] = $this->fromDefinition(new $moduleClass, $source, $version);
                }
            }
        }

        return $descriptors;
    }

    /** @param array<mixed> $extra */
    private function extractModuleClass(array $extra): ?string
    {
        foreach (['packman', 'flexcms'] as $key) {
            $section = $extra[$key] ?? null;
            if (is_array($section) && isset($section['module']) && is_string($section['module']) && $section['module'] !== '') {
                return $section['module'];
            }
        }

        return null;
    }

    /** @param array<mixed> $extra */
    private function classifySource(string $composerName, array $extra = []): DiscoverySource
    {
        $flexcms = $extra['flexcms'] ?? null;
        $layer = is_array($flexcms) && is_string($flexcms['layer'] ?? null) ? $flexcms['layer'] : null;
        if (in_array($layer, ['foundation', 'platform'], true)) {
            return DiscoverySource::Core;
        }
        if ($layer === 'cms' || $layer === 'product') {
            return DiscoverySource::Official;
        }
        $officialPrefixes = ['flexcms/'];
        if (function_exists('app') && app()->bound('config')) {
            $configured = config('flex-modules.official_prefixes', ['flexcms/']);
            if (is_array($configured)) {
                $officialPrefixes = array_values(array_filter($configured, 'is_string'));
            }
        }
        foreach ($officialPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($composerName, $prefix)) {
                return DiscoverySource::Official;
            }
        }
        if (str_starts_with($composerName, 'studio/')) {
            return DiscoverySource::Studio;
        }

        return DiscoverySource::Marketplace;
    }
}
