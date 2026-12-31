<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Flex\Content\Documents\Placement;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\Manifest;

/**
 * Extension contract allowing optional modules to participate in publication
 * snapshot collection, read-group loading, and live per-request block resolution
 * without CMS Publication hardcoding concrete block types or module classes.
 */
interface BlockSnapshotProvider
{
    public function supportsBlock(string $blockType): bool;

    public function supportsSource(string $source): bool;

    /**
     * Extracts collection name(s) required by this placement during PrepareRelease / PanelChanges.
     *
     * @return list<string>
     */
    public function requiredCollections(Placement $placement): array;

    /**
     * True when the block resolves live data per request (e.g. offer grid) rather than from confirmed snapshots.
     */
    public function isLive(string $blockType): bool;

    /**
     * Builds the CollectPageReferences read-group plan entry for a snapshot-backed placement.
     *
     * @param  array<string, mixed>  $context  Keys: slot, limit, limitSource, required, policyVersion, closedFields, manifest
     * @return ?array{referenceInput: array<string, mixed>, entryMeta: array<string, mixed>}
     */
    public function planReference(
        ExecutionContext $scope,
        Principal $viewer,
        Placement $placement,
        array $context,
    ): ?array;

    /**
     * Loads items for a planned CollectPageReferences read group from confirmed publication snapshots.
     *
     * @param  array<string, mixed>  $group
     * @return ?list<array<string, mixed>>
     */
    public function loadGroupItems(
        ExecutionContext $scope,
        Principal $viewer,
        Manifest $manifest,
        array $group,
    ): ?array;

    /**
     * Resolves a live (non-snapshot) block directly during ResolvePage.
     *
     * @param  array<string, mixed>  $context  Keys: slot, variant, canonicalPath, requestCache
     * @return ?array{block: array<string, mixed>, viewData: object, entities: array<string, array<string, mixed>>, requestCache: array<string, mixed>}
     */
    public function resolveLive(
        ExecutionContext $scope,
        Principal $viewer,
        Placement $placement,
        array $context,
    ): ?array;

    /**
     * Prepares a snapshot array for PanelChanges when sealing drafts.
     *
     * @return ?array<string, mixed>
     */
    public function prepareSnapshot(ExecutionContext $scope, Principal $viewer, string $collection, ?Manifest $base): ?array;

    /**
     * Schema default overrides for EffectiveValuesResolver (e.g. ['limit' => 6]).
     *
     * @return array<string, mixed>
     */
    public function schemaDefaults(string $blockType): array;
}
