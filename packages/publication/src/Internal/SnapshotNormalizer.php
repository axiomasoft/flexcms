<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Exceptions\PublicationException;

/**
 * Validates and canonicalizes external pickup-point collection snapshots so PostgreSQL jsonb
 * key reordering never breaks verification while ANY tampering of items, city, scope, locale,
 * schemaVersion, or sourceDigest fails closed (T11-R1-07).
 */
final class SnapshotNormalizer
{
    /** @var list<string> */
    private const array ALLOWED_ITEM_KEYS = [
        'id',
        'version',
        'title',
        'address',
        'cityId',
        'cityTitle',
        'cityVersion',
        'hoursText',
        'pickupRef',
        'photos',
        'district',
    ];

    /**
     * Validates snapshot shape, scope, locale, schemaVersion, city, items, and exact SHA-256 sourceDigest.
     *
     * @param  array<string, mixed>  $snapshotData
     * @return array{
     *     collectionKey: array{cityId: string, limit: int, afterId: ?string, schemaVersion: int},
     *     city: ?array{id: string, title: string, version: int},
     *     items: list<array<string, mixed>>,
     *     sourceDigest: string,
     *     schemaVersion: int,
     *     revision: string,
     *     canonical: array<string, mixed>
     * }
     */
    public static function verifyAndNormalize(ExecutionContext $scope, array $snapshotData, string $collectionName = ''): array
    {
        if (
            ($snapshotData['installationId'] ?? null) !== $scope->installationId
            || ($snapshotData['siteId'] ?? null) !== $scope->scope->scopeId
        ) {
            throw new PublicationException(
                'snapshot_scope_mismatch',
                403,
                "Snapshot '{$collectionName}' does not belong to current SiteScope.",
                ['collection' => $collectionName],
            );
        }

        $locale = $snapshotData['locale'] ?? null;
        if (! is_string($locale) || $locale !== $scope->locale) {
            throw new PublicationException(
                'snapshot_locale_mismatch',
                422,
                "Snapshot '{$collectionName}' locale does not match SiteScope.",
                ['collection' => $collectionName, 'locale' => $locale],
            );
        }

        $schemaVersion = $snapshotData['schemaVersion'] ?? null;
        if (! is_int($schemaVersion) || $schemaVersion < 1 || $schemaVersion > 2) {
            throw new PublicationException(
                'invalid_snapshot_schema',
                422,
                "Snapshot '{$collectionName}' has invalid schemaVersion.",
                ['collection' => $collectionName],
            );
        }

        $col = $snapshotData['collection'] ?? null;
        if (! is_array($col) || ! is_string($col['cityId'] ?? null) || trim($col['cityId']) === '') {
            throw new PublicationException(
                'invalid_snapshot_collection',
                422,
                "Snapshot '{$collectionName}' has invalid collection key.",
                ['collection' => $collectionName],
            );
        }
        $limit = $col['limit'] ?? null;
        if (! is_int($limit) || $limit < 1 || $limit > 100) {
            throw new PublicationException(
                'invalid_snapshot_collection',
                422,
                "Snapshot '{$collectionName}' has invalid limit.",
                ['collection' => $collectionName],
            );
        }
        $afterId = $col['afterId'] ?? null;
        if ($afterId !== null && ! is_string($afterId)) {
            throw new PublicationException(
                'invalid_snapshot_collection',
                422,
                "Snapshot '{$collectionName}' has invalid afterId.",
                ['collection' => $collectionName],
            );
        }

        $key = [
            'cityId' => $col['cityId'],
            'limit' => $limit,
            'afterId' => $afterId,
            'schemaVersion' => $schemaVersion,
        ];

        $cityRaw = $snapshotData['city'] ?? null;
        $city = null;
        if ($cityRaw !== null) {
            if (
                ! is_array($cityRaw)
                || ! is_string($cityRaw['id'] ?? null)
                || ! is_string($cityRaw['title'] ?? null)
                || ! is_int($cityRaw['version'] ?? null)
            ) {
                throw new PublicationException(
                    'invalid_snapshot_city',
                    422,
                    "Snapshot '{$collectionName}' has invalid city payload.",
                    ['collection' => $collectionName],
                );
            }
            $city = [
                'id' => $cityRaw['id'],
                'title' => $cityRaw['title'],
                'version' => $cityRaw['version'],
            ];
        }

        $itemsRaw = $snapshotData['items'] ?? null;
        if (! is_array($itemsRaw) || ! array_is_list($itemsRaw)) {
            throw new PublicationException(
                'invalid_snapshot_items',
                422,
                "Snapshot '{$collectionName}' items must be a list.",
                ['collection' => $collectionName],
            );
        }

        $items = [];
        foreach ($itemsRaw as $idx => $rawItem) {
            if (! is_array($rawItem)) {
                throw new PublicationException(
                    'invalid_snapshot_items',
                    422,
                    "Snapshot '{$collectionName}' item #{$idx} must be an object.",
                    ['collection' => $collectionName, 'index' => $idx],
                );
            }
            foreach (array_keys($rawItem) as $itemKey) {
                if (! in_array((string) $itemKey, self::ALLOWED_ITEM_KEYS, true)) {
                    throw new PublicationException(
                        'invalid_snapshot_items',
                        422,
                        "Snapshot '{$collectionName}' item #{$idx} contains unknown key '{$itemKey}'.",
                        ['collection' => $collectionName, 'index' => $idx, 'key' => $itemKey],
                    );
                }
            }
            if (
                ! is_string($rawItem['id'] ?? null)
                || ! is_int($rawItem['version'] ?? null)
                || ! is_string($rawItem['title'] ?? null)
                || ! is_string($rawItem['cityId'] ?? null)
                || ! is_string($rawItem['cityTitle'] ?? null)
            ) {
                throw new PublicationException(
                    'invalid_snapshot_items',
                    422,
                    "Snapshot '{$collectionName}' item #{$idx} is missing required fields.",
                    ['collection' => $collectionName, 'index' => $idx],
                );
            }

            $pickupRef = null;
            if (array_key_exists('pickupRef', $rawItem) && $rawItem['pickupRef'] !== null) {
                if (
                    ! is_array($rawItem['pickupRef'])
                    || ! is_string($rawItem['pickupRef']['provider'] ?? null)
                    || ! is_string($rawItem['pickupRef']['code'] ?? null)
                ) {
                    throw new PublicationException(
                        'invalid_snapshot_items',
                        422,
                        "Snapshot '{$collectionName}' item #{$idx} has invalid pickupRef.",
                        ['collection' => $collectionName, 'index' => $idx],
                    );
                }
                $pickupRef = [
                    'provider' => $rawItem['pickupRef']['provider'],
                    'code' => $rawItem['pickupRef']['code'],
                ];
            }

            $photosRaw = $rawItem['photos'] ?? [];
            if (! is_array($photosRaw) || ! array_is_list($photosRaw)) {
                throw new PublicationException(
                    'invalid_snapshot_items',
                    422,
                    "Snapshot '{$collectionName}' item #{$idx} photos must be a list.",
                    ['collection' => $collectionName, 'index' => $idx],
                );
            }
            $photos = [];
            foreach ($photosRaw as $p) {
                if (
                    ! is_array($p)
                    || ! is_int($p['position'] ?? null)
                    || ! is_string($p['fileRef'] ?? null)
                    || ! is_string($p['alt'] ?? null)
                    || ! is_bool($p['decorative'] ?? null)
                ) {
                    throw new PublicationException(
                        'invalid_snapshot_items',
                        422,
                        "Snapshot '{$collectionName}' item #{$idx} contains invalid photo entry.",
                        ['collection' => $collectionName, 'index' => $idx],
                    );
                }
                $photos[] = [
                    'position' => $p['position'],
                    'fileRef' => $p['fileRef'],
                    'alt' => $p['alt'],
                    'decorative' => $p['decorative'],
                ];
            }

            $normItem = [
                'id' => $rawItem['id'],
                'version' => $rawItem['version'],
                'title' => $rawItem['title'],
                'address' => array_key_exists('address', $rawItem) && is_string($rawItem['address']) ? $rawItem['address'] : null,
                'cityId' => $rawItem['cityId'],
                'cityTitle' => $rawItem['cityTitle'],
            ];
            if (array_key_exists('cityVersion', $rawItem)) {
                if (! is_int($rawItem['cityVersion'])) {
                    throw new PublicationException('invalid_snapshot_items', 422, "Invalid cityVersion in snapshot '{$collectionName}'.");
                }
                $normItem['cityVersion'] = $rawItem['cityVersion'];
            }
            $normItem['hoursText'] = array_key_exists('hoursText', $rawItem) && is_string($rawItem['hoursText']) ? $rawItem['hoursText'] : null;
            $normItem['pickupRef'] = $pickupRef;
            $normItem['photos'] = $photos;
            if ($schemaVersion >= 2 || array_key_exists('district', $rawItem)) {
                $normItem['district'] = array_key_exists('district', $rawItem) && is_string($rawItem['district']) ? $rawItem['district'] : null;
            }

            $items[] = $normItem;
        }

        $expectedDigest = $snapshotData['sourceDigest'] ?? null;
        if (! is_string($expectedDigest) || preg_match('/^[0-9a-f]{64}$/', $expectedDigest) !== 1) {
            throw new PublicationException(
                'source_changed',
                409,
                "Snapshot '{$collectionName}' has missing or malformed sourceDigest.",
                ['collection' => $collectionName],
            );
        }

        $actualDigest = hash('sha256', json_encode([
            'city' => $city,
            'collection' => $key,
            'installationId' => $scope->installationId,
            'items' => $items,
            'locale' => $scope->locale,
            'siteId' => $scope->scope->scopeId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (! hash_equals($expectedDigest, $actualDigest)) {
            throw new PublicationException(
                'source_changed',
                409,
                "Snapshot '{$collectionName}' payload does not match its declared sourceDigest.",
                [
                    'collection' => $collectionName,
                    'expectedDigest' => $expectedDigest,
                    'actualDigest' => $actualDigest,
                ],
            );
        }

        $revision = is_string($snapshotData['revision'] ?? null) && trim($snapshotData['revision']) !== ''
            ? $snapshotData['revision']
            : 'r1';

        return [
            'collectionKey' => $key,
            'city' => $city,
            'items' => $items,
            'sourceDigest' => $expectedDigest,
            'schemaVersion' => $schemaVersion,
            'revision' => $revision,
            'canonical' => [
                'revision' => $revision,
                'installationId' => $scope->installationId,
                'siteId' => $scope->scope->scopeId,
                'locale' => $scope->locale,
                'schemaVersion' => $schemaVersion,
                'collection' => $key,
                'city' => $city,
                'items' => $items,
                'sourceDigest' => $expectedDigest,
            ],
        ];
    }
}
