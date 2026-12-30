<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Compiler;

use FlexCMS\Foundation\Modules\Data\CompiledModules;
use FlexCMS\Foundation\Modules\Data\ModuleDescriptor;
use FlexCMS\Foundation\Modules\Enums\DiscoverySource;

/**
 * Compiles discovered module descriptors into a validated, scalar-only CompiledModules manifest.
 */
final readonly class ModuleCompiler
{
    public function __construct(
        private DependencyGraphSolver $solver = new DependencyGraphSolver,
        private ConflictDetector $conflicts = new ConflictDetector,
    ) {}

    /**
     * @param  list<ModuleDescriptor>  $descriptors
     */
    public function compile(array $descriptors, int $stateEpoch = 1): CompiledModules
    {
        $ordered = $this->solver->solve($descriptors);
        $this->conflicts->assertClean($ordered);

        $routeTable = [];
        $permissionTable = [];
        $blockTable = [];
        $slotTable = [];
        $operationTable = [];
        $facetIndex = [];
        $extenderBindings = [];

        foreach ($ordered as $descriptor) {
            foreach ($descriptor->routes as $route) {
                $method = strtoupper(trim($route['method']));
                $uri = ConflictDetector::normalizeRouteUri($route['uri']);
                $routeTable[$method.' '.$uri] = [
                    'module' => $descriptor->name,
                    'method' => $method,
                    'uri' => $uri,
                    'action' => $route['action'],
                    ...isset($route['name']) ? ['name' => $route['name']] : [],
                    ...isset($route['middleware']) ? ['middleware' => $route['middleware']] : [],
                ];
            }

            foreach ($descriptor->permissions as $permission) {
                $permissionTable[$permission] = $descriptor->name;
            }

            foreach ($descriptor->blocks as $block) {
                $blockTable[$block] = $descriptor->name;
            }

            foreach ($descriptor->slotContributions as $contribution) {
                $slotTable[$contribution['slot']][] = [
                    'module' => $descriptor->name,
                    'id' => $contribution['id'],
                    'implementation' => $contribution['implementation'],
                    'priority' => $contribution['priority'] ?? 0,
                    'key' => $contribution['key'] ?? null,
                ];
            }

            foreach ($descriptor->operationIds as $operationId) {
                $operationTable[$operationId] = $descriptor->name;
            }

            foreach ($descriptor->facets as $facet) {
                $facetIndex[$facet][] = $descriptor->name;
            }

            foreach ($descriptor->extenders as $extender) {
                $extenderBindings[] = $extender;
            }
        }

        foreach ($slotTable as $slot => $entries) {
            usort($entries, static function (array $a, array $b): int {
                $byPriority = $a['priority'] <=> $b['priority'];

                return $byPriority !== 0 ? $byPriority : strcmp($a['id'], $b['id']);
            });
            $slotTable[$slot] = $entries;
        }

        ksort($routeTable, SORT_STRING);
        ksort($permissionTable, SORT_STRING);
        ksort($blockTable, SORT_STRING);
        ksort($slotTable, SORT_STRING);
        ksort($operationTable, SORT_STRING);
        ksort($facetIndex, SORT_STRING);

        return new CompiledModules(
            schemaVersion: CompiledModules::SCHEMA_VERSION,
            stateEpoch: $stateEpoch,
            containsClosures: false,
            discoveryOrder: DiscoverySource::orderedValues(),
            modules: $ordered,
            routeTable: $routeTable,
            permissionTable: $permissionTable,
            blockTable: $blockTable,
            slotTable: $slotTable,
            operationTable: $operationTable,
            facetIndex: $facetIndex,
            extenderBindings: $extenderBindings,
        );
    }
}
