<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Media\Publication\PlacementRef;
use FlexCMS\Media\Publication\PlacementVisibilityService;
use FlexCMS\Media\Publication\PreparedPlacement;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\ContentBridge;
use FlexCMS\Publication\Internal\ScopeContext;
use stdClass;

/**
 * Verifies every image usage in candidate pages has a placement-bound,
 * unrevoked, C10-permitted media grant (T11-R1-01/02).
 * Rejects mismatched consumer/location_hash, extra unused grants,
 * duplicate grants, and missing RestrictionJournal.
 */
final class PublicationMediaVerifier
{
    /**
     * @param  array<string, array<string, Revision>>  $afterRevs
     * @param  list<PreparedPlacement>  $selectedGrants
     * @return list<array<string, mixed>>
     */
    public function verify(
        object $scope,
        array $afterRevs,
        array $selectedGrants,
        ?Manifest $activeManifest,
    ): array {
        /** @var array<string, array{nodeId: string, locale: string, consumer: ?string, instance: string, slot: string, locationHash: string, fileRef: string}> $usagesByConsumerLoc */
        $usagesByConsumerLoc = [];
        /** @var array<string, array{nodeId: string, locale: string, consumer: ?string, instance: string, slot: string, locationHash: string, fileRef: string}> $usagesByNodeLoc */
        $usagesByNodeLoc = [];

        foreach ($afterRevs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                if (! $rev->body instanceof PageBody) {
                    continue;
                }
                $consumer = $this->resolvePageConsumerId($nodeId);
                $pageUsages = [];
                $this->collectImageUsagesFromSlots($rev->body->slots, $pageUsages);
                foreach ($pageUsages as $u) {
                    $locHash = hash('sha256', json_encode([$u['instance'], $u['slot']], JSON_THROW_ON_ERROR));
                    $entry = [
                        'nodeId' => $nodeId,
                        'locale' => $locale,
                        'consumer' => $consumer,
                        'instance' => $u['instance'],
                        'slot' => $u['slot'],
                        'locationHash' => $locHash,
                        'fileRef' => $u['fileRef'],
                    ];
                    $usagesByNodeLoc["{$locale}|{$nodeId}|{$locHash}"] = $entry;
                    $usagesByConsumerLoc["{$locale}|{$consumer}|{$locHash}"] = $entry;
                }
            }
        }

        if ($usagesByNodeLoc === [] && $selectedGrants === []) {
            return [];
        }

        if (! app()->bound(PlacementVisibilityService::class)) {
            throw new PublicationException(
                'journal_unavailable',
                503,
                'PlacementVisibilityService is required to verify media placements.',
            );
        }
        $grantsRepo = app(PlacementVisibilityService::class);

        /** @var array<string, array<string, mixed>> $matchedByNodeLoc */
        $matchedByNodeLoc = [];

        foreach ($selectedGrants as $prepared) {
            $matched = $this->verifySelectedGrant($scope, $grantsRepo, $prepared, $usagesByConsumerLoc, $matchedByNodeLoc);
            $matchedByNodeLoc[$matched['nodeKey']] = $matched['record'];
        }

        if ($activeManifest instanceof Manifest) {
            foreach ($activeManifest->grants as $existing) {
                if (! is_array($existing)) {
                    continue;
                }
                $matched = $this->verifyRetainedGrant($scope, $grantsRepo, $existing, $usagesByConsumerLoc, $matchedByNodeLoc);
                if ($matched !== null) {
                    $matchedByNodeLoc[$matched['nodeKey']] = $matched['record'];
                }
            }
        }

        foreach ($usagesByNodeLoc as $nodeKey => $usage) {
            if (! isset($matchedByNodeLoc[$nodeKey])) {
                throw new PublicationException(
                    'media_not_ready',
                    409,
                    "Image usage '{$usage['nodeId']}/{$usage['instance']}/{$usage['slot']}' (file '{$usage['fileRef']}') has no verified placement-bound grant.",
                    [
                        'nodeId' => $usage['nodeId'],
                        'instance' => $usage['instance'],
                        'slot' => $usage['slot'],
                        'locationHash' => $usage['locationHash'],
                        'fileRef' => $usage['fileRef'],
                    ],
                );
            }
        }

        return array_values($matchedByNodeLoc);
    }

    /**
     * @param  array<string, array{nodeId: string, locale: string, consumer: ?string, instance: string, slot: string, locationHash: string, fileRef: string}>  $usagesByConsumerLoc
     * @param  array<string, array<string, mixed>>  $matchedByNodeLoc
     * @return array{nodeKey: string, record: array<string, mixed>}
     */
    private function verifySelectedGrant(
        object $scope,
        PlacementVisibilityService $grantsRepo,
        PreparedPlacement $prepared,
        array $usagesByConsumerLoc,
        array $matchedByNodeLoc,
    ): array {
        try {
            [$source, $row] = ContentBridge::placementPair($grantsRepo, $scope, $prepared->ref);
            ContentBridge::placementAllowed($grantsRepo, $scope, $source, $row);
        } catch (\Throwable $e) {
            throw new PublicationException(
                $e->getMessage(),
                $e->getCode() !== 0 ? (int) $e->getCode() : 409,
                "Media grant '{$prepared->ref->id}' rejected: {$e->getMessage()}.",
                ['grantId' => $prepared->ref->id],
                $e,
            );
        }

        if (! $row instanceof stdClass) {
            throw new PublicationException('grant_changed', 409, "Media grant '{$prepared->ref->id}' row invalid.", ['grantId' => $prepared->ref->id]);
        }
        $currentGrant = PreparedPlacement::fromRow($row);
        if (! $prepared->equals($currentGrant) || ! hash_equals($currentGrant->sha256, $prepared->sha256)) {
            throw new PublicationException(
                'grant_changed',
                409,
                "Media grant '{$prepared->ref->id}' changed since preparation.",
                ['grantId' => $prepared->ref->id],
            );
        }

        $rowLocale = self::str($row->locale);
        $rowConsumer = self::str($row->consumer);
        $rowLocHash = self::str($row->location_hash);
        $rowFileRef = self::str($row->file_ref);
        $consumerKey = "{$rowLocale}|{$rowConsumer}|{$rowLocHash}";

        $usage = $usagesByConsumerLoc[$consumerKey] ?? null;
        if ($usage === null) {
            throw new PublicationException(
                'grant_use_mismatch',
                409,
                "Media grant '{$prepared->ref->id}' does not match any candidate placement (consumer/location mismatch or unused grant).",
                [
                    'grantId' => $prepared->ref->id,
                    'consumer' => $rowConsumer,
                    'locationHash' => $rowLocHash,
                    'locale' => $rowLocale,
                ],
            );
        }
        if ($usage['fileRef'] !== $rowFileRef) {
            throw new PublicationException(
                'grant_file_mismatch',
                409,
                "Media grant '{$prepared->ref->id}' fileRef does not match placement '{$usage['nodeId']}/{$usage['instance']}/{$usage['slot']}'.",
                ['grantId' => $prepared->ref->id, 'expectedFileRef' => $usage['fileRef'], 'grantFileRef' => $rowFileRef],
            );
        }

        $nodeKey = "{$usage['locale']}|{$usage['nodeId']}|{$usage['locationHash']}";
        if (isset($matchedByNodeLoc[$nodeKey])) {
            throw new PublicationException(
                'duplicate_grant_for_use',
                409,
                "Duplicate media grant provided for '{$usage['nodeId']}/{$usage['instance']}/{$usage['slot']}'.",
                ['grantId' => $prepared->ref->id, 'nodeId' => $usage['nodeId'], 'instance' => $usage['instance']],
            );
        }

        return [
            'nodeKey' => $nodeKey,
            'record' => [
                'grantId' => $prepared->ref->id,
                'version' => $prepared->ref->version,
                'locale' => $rowLocale,
                'nodeId' => $usage['nodeId'],
                'consumer' => $rowConsumer,
                'instance' => $usage['instance'],
                'slot' => $usage['slot'],
                'locationHash' => $rowLocHash,
                'fileRef' => $rowFileRef,
                'sourceVersion' => self::int($row->source_version),
                'useId' => $prepared->useId,
                'profile' => $prepared->profile,
                'sha256' => $prepared->sha256,
                'mimeType' => $prepared->mimeType,
                'sizeBytes' => $prepared->sizeBytes,
                'width' => $prepared->width,
                'height' => $prepared->height,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, array{nodeId: string, locale: string, consumer: ?string, instance: string, slot: string, locationHash: string, fileRef: string}>  $usagesByConsumerLoc
     * @param  array<string, array<string, mixed>>  $matchedByNodeLoc
     * @return ?array{nodeKey: string, record: array<string, mixed>}
     */
    private function verifyRetainedGrant(
        object $scope,
        PlacementVisibilityService $grantsRepo,
        array $existing,
        array $usagesByConsumerLoc,
        array $matchedByNodeLoc,
    ): ?array {
        $ctx = ScopeContext::from($scope);
        $grantId = (string) ($existing['grantId'] ?? '');
        $version = (int) ($existing['version'] ?? 1);
        $exLocale = (string) ($existing['locale'] ?? $ctx->locale);
        $exConsumer = (string) ($existing['consumer'] ?? '');
        $exLocHash = (string) ($existing['locationHash'] ?? '');
        $exFileRef = (string) ($existing['fileRef'] ?? '');
        if ($grantId === '' || $exConsumer === '' || $exLocHash === '' || $exFileRef === '') {
            return null;
        }

        $consumerKey = "{$exLocale}|{$exConsumer}|{$exLocHash}";
        $usage = $usagesByConsumerLoc[$consumerKey] ?? null;
        if ($usage === null || $usage['fileRef'] !== $exFileRef) {
            return null;
        }

        $nodeKey = "{$usage['locale']}|{$usage['nodeId']}|{$usage['locationHash']}";
        if (isset($matchedByNodeLoc[$nodeKey])) {
            return null;
        }

        try {
            [$source, $row] = ContentBridge::placementPair($grantsRepo, $scope, new PlacementRef($grantId, $version));
            ContentBridge::placementAllowed($grantsRepo, $scope, $source, $row);
        } catch (\Throwable $e) {
            throw new PublicationException(
                $e->getMessage(),
                $e->getCode() !== 0 ? (int) $e->getCode() : 410,
                "Retained media grant '{$grantId}' is no longer permitted: {$e->getMessage()}.",
                ['grantId' => $grantId, 'fileRef' => $exFileRef],
                $e,
            );
        }

        if (! $row instanceof stdClass) {
            throw new PublicationException('grant_use_mismatch', 409, "Retained media grant '{$grantId}' row invalid.", ['grantId' => $grantId]);
        }

        if (
            self::str($row->consumer) !== $exConsumer
            || self::str($row->location_hash) !== $exLocHash
            || self::str($row->file_ref) !== $exFileRef
            || self::str($row->locale) !== $exLocale
        ) {
            throw new PublicationException(
                'grant_use_mismatch',
                409,
                "Retained media grant '{$grantId}' identity drifted from stored grant row.",
                ['grantId' => $grantId],
            );
        }

        return [
            'nodeKey' => $nodeKey,
            'record' => [
                'grantId' => $grantId,
                'version' => $version,
                'locale' => $exLocale,
                'nodeId' => $usage['nodeId'],
                'consumer' => $exConsumer,
                'instance' => $usage['instance'],
                'slot' => $usage['slot'],
                'locationHash' => $exLocHash,
                'fileRef' => $exFileRef,
                'sourceVersion' => self::int($row->source_version),
                'useId' => self::str($row->use_id),
                'profile' => self::str($row->profile),
                'sha256' => self::str($row->sha256),
                'mimeType' => self::str($row->mime_type),
                'sizeBytes' => self::int($row->size_bytes),
                'width' => self::int($row->width),
                'height' => self::int($row->height),
            ],
        ];
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  list<array{instance: string, slot: string, fileRef: string}>  $out
     */
    private function collectImageUsagesFromSlots(array $slots, array &$out): void
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $keys = array_keys($placement->overrides);
                sort($keys, SORT_STRING);
                foreach ($keys as $fieldId) {
                    $val = $placement->overrides[$fieldId];
                    if (is_array($val) && is_string($val['fileRef'] ?? null) && $val['fileRef'] !== '') {
                        $out[] = [
                            'instance' => $placement->instance,
                            'slot' => $fieldId,
                            'fileRef' => $val['fileRef'],
                        ];
                    }
                }
                if ($placement->slots !== []) {
                    $this->collectImageUsagesFromSlots($placement->slots, $out);
                }
            }
        }
    }

    private function resolvePageConsumerId(string $nodeId): string
    {
        return $nodeId;
    }

    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int) $value : 0;
    }
}
