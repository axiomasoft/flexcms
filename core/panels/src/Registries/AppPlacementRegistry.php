<?php

declare(strict_types=1);

namespace Flex\Panels\Registries;

use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use Flex\Sdk\Placements\PlacementSlot;
use Flex\Sdk\Placements\PlacementSurfaceMode;
use InvalidArgumentException;
use JsonException;

/**
 * Cross-cell placement registry reading AOT snapshots (`modules.json` / `CompiledModules`)
 * and serializing `ui-bootstrap/v1` payloads (ADR-007, K09).
 */
final class AppPlacementRegistry
{
    public const string BOOTSTRAP_SCHEMA = 'ui-bootstrap/v1';

    /** @var array<string, AppPlacementDescriptor> */
    private array $placements = [];

    public function register(AppPlacementDescriptor $placement): self
    {
        $known = $this->placements[$placement->placementId] ?? null;
        if ($known !== null && $known->toArray() !== $placement->toArray()) {
            throw new InvalidArgumentException("Conflicting placement {$placement->placementId}.");
        }
        $this->placements[$placement->placementId] = $placement;

        return $this;
    }

    /**
     * @param  iterable<AppPlacementDescriptor>  $placements
     */
    public function registerMany(iterable $placements): self
    {
        foreach ($placements as $placement) {
            $this->register($placement);
        }

        return $this;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function loadFromSnapshotArray(array $snapshot): self
    {
        // A cross-cell snapshot can contain the same contribution at the top
        // level and in its module. Conflicting definitions must never win by order.
        $this->readPlacements($snapshot);
        $modules = $snapshot['modules'] ?? [];
        if (! is_array($modules)) {
            throw new InvalidArgumentException('Invalid placement modules.');
        }
        foreach ($modules as $module) {
            if (! is_array($module)) {
                throw new InvalidArgumentException('Invalid placement module.');
            }
            $this->readPlacements($module);
        }

        return $this;
    }

    /** @param array<array-key, mixed> $section */
    private function readPlacements(array $section): void
    {
        if (! array_key_exists('placements', $section)) {
            return;
        }
        $rows = $section['placements'];
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new InvalidArgumentException('Expected a list of placements.');
        }
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Invalid placement descriptor.');
            }
            /** @var array<string, mixed> $row */
            $this->register(AppPlacementDescriptor::fromArray($row));
        }
    }

    public function loadFromSnapshotFile(string $jsonPath): self
    {
        if (! is_file($jsonPath)) {
            throw new InvalidArgumentException(sprintf('Placement snapshot file not found: %s', $jsonPath));
        }

        $raw = file_get_contents($jsonPath);
        if ($raw === false) {
            throw new InvalidArgumentException(sprintf('Unable to read placement snapshot file: %s', $jsonPath));
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException(sprintf('Invalid JSON in placement snapshot file [%s]: %s', $jsonPath, $e->getMessage()), previous: $e);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException(sprintf('Placement snapshot file [%s] must contain a JSON object.', $jsonPath));
        }

        /** @var array<string, mixed> $decoded */
        return $this->loadFromSnapshotArray($decoded);
    }

    public function loadFromCompiledModules(CompiledModules $compiled): self
    {
        foreach ($compiled->modules as $descriptor) {
            $this->registerMany($descriptor->placements);
        }

        return $this;
    }

    /**
     * @return list<AppPlacementDescriptor>
     */
    public function all(): array
    {
        $list = array_values($this->placements);
        usort($list, static function (AppPlacementDescriptor $a, AppPlacementDescriptor $b): int {
            $bySort = $a->sortOrder <=> $b->sortOrder;

            return $bySort !== 0 ? $bySort : strcmp($a->placementId, $b->placementId);
        });

        return $list;
    }

    /**
     * @return list<AppPlacementDescriptor>
     */
    public function forSlot(
        PlacementSlot $slot,
        ?string $entityType = null,
        ?PlacementSurfaceMode $surfaceMode = null,
    ): array {
        $matches = [];
        foreach ($this->all() as $placement) {
            if ($placement->slot !== $slot) {
                continue;
            }
            if ($surfaceMode instanceof PlacementSurfaceMode && $placement->surfaceMode !== $surfaceMode) {
                continue;
            }
            if ($entityType !== null && $placement->targetEntityTypes !== [] && ! in_array($entityType, $placement->targetEntityTypes, true)) {
                continue;
            }
            $matches[] = $placement;
        }

        return $matches;
    }

    /**
     * @param  (callable(string): bool)|null  $entitlementChecker
     * @param  (callable(string): bool)|null  $permissionChecker
     * @return array{
     *     schema: string,
     *     placements: list<array{
     *         placementId: string,
     *         appSlug: string,
     *         slot: string,
     *         surfaceMode: string,
     *         title: string,
     *         entrypoint: string,
     *         requiredAppSlot: ?string,
     *         requiredPermission: ?string,
     *         targetEntityTypes: list<string>,
     *         sortOrder: int,
     *     }>,
     * }
     */
    public function toUiBootstrapPayload(
        ?callable $entitlementChecker = null,
        ?callable $permissionChecker = null,
        ?PlacementSurfaceMode $surfaceMode = null,
    ): array {
        $entries = [];
        foreach ($this->all() as $placement) {
            if ($surfaceMode instanceof PlacementSurfaceMode && $placement->surfaceMode !== $surfaceMode) {
                continue;
            }
            if ($placement->requiredAppSlot !== null && ($entitlementChecker === null || ! $entitlementChecker($placement->requiredAppSlot))) {
                continue;
            }
            if ($placement->requiredPermission !== null && ($permissionChecker === null || ! $permissionChecker($placement->requiredPermission))) {
                continue;
            }
            $entries[] = $placement->toArray();
        }

        return [
            'schema' => self::BOOTSTRAP_SCHEMA,
            'placements' => $entries,
        ];
    }
}
