<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Registries;

use FlexCMS\Foundation\Modules\Data\CompiledModules;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Placements\PlacementSlot;
use FlexCMS\Sdk\Placements\PlacementSurfaceMode;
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
        if (isset($snapshot['placements']) && is_array($snapshot['placements'])) {
            foreach ($snapshot['placements'] as $raw) {
                if (is_array($raw)) {
                    /** @var array<string, mixed> $raw */
                    $this->register(self::deserializePlacement($raw));
                }
            }
        }

        if (isset($snapshot['modules']) && is_array($snapshot['modules'])) {
            foreach ($snapshot['modules'] as $module) {
                if (! is_array($module) || ! isset($module['placements']) || ! is_array($module['placements'])) {
                    continue;
                }
                foreach ($module['placements'] as $raw) {
                    if (is_array($raw)) {
                        /** @var array<string, mixed> $raw */
                        $this->register(self::deserializePlacement($raw));
                    }
                }
            }
        }

        return $this;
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
            $rawPlacements = $descriptor->rawMetadata['placements'] ?? null;
            if (! is_array($rawPlacements)) {
                continue;
            }
            foreach ($rawPlacements as $raw) {
                if ($raw instanceof AppPlacementDescriptor) {
                    $this->register($raw);
                } elseif (is_array($raw)) {
                    /** @var array<string, mixed> $raw */
                    $this->register(self::deserializePlacement($raw));
                }
            }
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
            if ($placement->requiredAppSlot !== null && $entitlementChecker !== null && ! $entitlementChecker($placement->requiredAppSlot)) {
                continue;
            }
            if ($placement->requiredPermission !== null && $permissionChecker !== null && ! $permissionChecker($placement->requiredPermission)) {
                continue;
            }
            $entries[] = self::serializePlacement($placement);
        }

        return [
            'schema' => self::BOOTSTRAP_SCHEMA,
            'placements' => $entries,
        ];
    }

    /**
     * @return array{
     *     placementId: string,
     *     appSlug: string,
     *     slot: string,
     *     surfaceMode: string,
     *     title: string,
     *     entrypoint: string,
     *     requiredAppSlot: ?string,
     *     requiredPermission: ?string,
     *     targetEntityTypes: list<string>,
     *     sortOrder: int,
     * }
     */
    public static function serializePlacement(AppPlacementDescriptor $placement): array
    {
        return [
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

    /**
     * @param  array<string, mixed>  $data
     */
    public static function deserializePlacement(array $data): AppPlacementDescriptor
    {
        $placementId = $data['placementId'] ?? null;
        $appSlug = $data['appSlug'] ?? null;
        $slot = $data['slot'] ?? null;
        $surfaceMode = $data['surfaceMode'] ?? null;
        $title = $data['title'] ?? null;
        $entrypoint = $data['entrypoint'] ?? null;

        if (! is_string($placementId)
            || ! is_string($appSlug)
            || ! is_string($slot)
            || ! is_string($surfaceMode)
            || ! is_string($title)
            || ! is_string($entrypoint)) {
            throw new InvalidArgumentException('Serialized AppPlacementDescriptor requires string placementId, appSlug, slot, surfaceMode, title, and entrypoint.');
        }

        /** @var list<string> $targetEntityTypes */
        $targetEntityTypes = [];
        if (isset($data['targetEntityTypes']) && is_array($data['targetEntityTypes'])) {
            foreach ($data['targetEntityTypes'] as $target) {
                if (is_string($target)) {
                    $targetEntityTypes[] = $target;
                }
            }
        }

        return new AppPlacementDescriptor(
            placementId: $placementId,
            appSlug: $appSlug,
            slot: PlacementSlot::from($slot),
            surfaceMode: PlacementSurfaceMode::from($surfaceMode),
            title: $title,
            entrypoint: $entrypoint,
            requiredAppSlot: isset($data['requiredAppSlot']) && is_string($data['requiredAppSlot']) ? $data['requiredAppSlot'] : null,
            requiredPermission: isset($data['requiredPermission']) && is_string($data['requiredPermission']) ? $data['requiredPermission'] : null,
            targetEntityTypes: $targetEntityTypes,
            sortOrder: isset($data['sortOrder']) && is_int($data['sortOrder']) ? $data['sortOrder'] : 100,
        );
    }
}
