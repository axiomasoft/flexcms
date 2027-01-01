<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Discovery;

use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Modules\Contracts\WithBlocks;
use Flex\Foundation\Modules\Contracts\WithBlueprints;
use Flex\Foundation\Modules\Contracts\WithCompileTimeDiscovery;
use Flex\Foundation\Modules\Contracts\WithEvents;
use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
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
 * Builds offline descriptors from the inventory in DiscoverySource order.
 * Never touches the database.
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
        // Flex platform facets
        WithPanelContributions::class,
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
        private ModuleInventory $inventory = new ModuleInventory,
    ) {}

    /**
     * @param  array<string, list<ModuleDefinition|class-string<ModuleDefinition>|ModuleDescriptor>>  $sources
     * @return list<ModuleDescriptor>
     */
    public function discover(array $sources = []): array
    {
        /** @var list<ModuleDescriptor> $discovered */
        $discovered = [];

        if ($sources === []) {
            foreach ($this->inventory->packages() as $package) {
                $discovered[] = $this->fromDefinition(new ($package->class), $package->source, $package->version);
            }

            return $discovered;
        }

        foreach (DiscoverySource::ordered() as $source) {
            $entries = $sources[$source->value] ?? [];
            foreach ($entries as $entry) {
                $discovered[] = $this->normalizeEntry($entry, $source);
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
            panelContributions: $definition instanceof WithPanelContributions ? $definition->panelContributions() : [],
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
}
