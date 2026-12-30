<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Publication;

use Examples\PickupDemo\Queries\ListPickupPoints;
use Examples\PickupDemo\Queries\PointSelection;
use Examples\PickupDemo\Queries\PreparePointSnapshot;
use FlexCMS\Content\Blueprints\Snapshots\CollectionKey;
use FlexCMS\Content\Blueprints\Snapshots\ConfirmedSnapshot;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Contracts\BlockSnapshotProvider;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Support\SnapshotNormalizer;

final readonly class PickupPointsSnapshotProvider implements BlockSnapshotProvider
{
    public const string BLOCK_TYPE = 'studio.pickup-points';

    public function __construct(
        private ?ListPickupPoints $listPickupPoints = null,
    ) {}

    public function supportsBlock(string $blockType): bool
    {
        return $blockType === self::BLOCK_TYPE;
    }

    public function supportsSource(string $source): bool
    {
        return str_starts_with($source, self::BLOCK_TYPE.':');
    }

    public function requiredCollections(Placement $placement): array
    {
        $col = (string) ($placement->overrides['collection'] ?? 'city');

        return $col !== '' ? [$col] : [];
    }

    public function isLive(string $blockType): bool
    {
        return false;
    }

    public function planReference(ExecutionContext $scope, Principal $viewer, Placement $placement, array $context): array
    {
        /** @var Manifest $manifest */
        $manifest = $context['manifest'];
        $collection = (string) ($placement->overrides['collection'] ?? 'city');
        $afterId = is_string($placement->overrides['afterId'] ?? null) ? $placement->overrides['afterId'] : null;

        $snapData = $manifest->snapshots[$collection] ?? null;
        $snapSchemaVer = is_array($snapData) ? (int) ($snapData['schemaVersion'] ?? 1) : 1;
        $snapDigest = is_array($snapData) ? (string) ($snapData['sourceDigest'] ?? '') : '';

        $allowedFields = ['id', 'title', 'address'];
        if ($snapSchemaVer >= 2) {
            $allowedFields[] = 'district';
        }

        return [
            'referenceInput' => [
                'instance' => $placement->instance,
                'type' => $placement->type,
                'source' => self::BLOCK_TYPE.':'.$collection,
                'sourceVersion' => "v{$snapSchemaVer}:{$snapDigest}",
                'entityPrefix' => 'point',
                'collection' => $collection,
                'limit' => (int) ($context['limit'] ?? 6),
                'afterId' => $afterId,
                'visible' => true,
                'fallbackActive' => false,
                'required' => (bool) ($context['required'] ?? false),
                'policyVersion' => (string) ($context['policyVersion'] ?? 'v1'),
                'allowedFields' => $allowedFields,
                'closedFields' => (array) ($context['closedFields'] ?? []),
                'requiredFields' => ['id', 'title', 'address'],
            ],
            'entryMeta' => [
                'collection' => $collection,
                'label' => 'Пункты выдачи',
                'emptyText' => 'Пункты выдачи не найдены',
            ],
        ];
    }

    public function loadGroupItems(ExecutionContext $scope, Principal $viewer, Manifest $manifest, array $group): ?array
    {
        $collection = (string) ($group['collection'] ?? 'city');
        $snapData = $manifest->snapshots[$collection] ?? null;
        $reader = $this->listPickupPoints;
        if (! $reader instanceof ListPickupPoints && function_exists('app') && app()->bound(ListPickupPoints::class)) {
            $reader = app(ListPickupPoints::class);
        }
        if (! is_array($snapData) || $reader === null) {
            return null;
        }

        $verified = SnapshotNormalizer::verifyAndNormalize($scope, $snapData, $collection);
        $revLabel = $verified['revision'];
        if (strtolower(trim($revLabel)) === 'draft' || trim($revLabel) === '') {
            $revLabel = 'r'.$manifest->generation;
        }
        $keyArray = $verified['collectionKey'];
        $collectionKey = new CollectionKey(
            cityId: $keyArray['cityId'],
            limit: $keyArray['limit'],
            afterId: $keyArray['afterId'],
            schemaVersion: $keyArray['schemaVersion'],
        );

        $confirmed = new ConfirmedSnapshot(
            revision: $revLabel,
            generation: 'g'.$manifest->generation,
            confirmedBy: 'flexcms/publication',
            installationId: $scope->installationId,
            siteId: $scope->scope->scopeId,
            locale: $scope->locale,
            schemaVersion: $verified['schemaVersion'],
            collectionKey: $collectionKey,
            city: $verified['city'],
            items: $verified['items'],
            sourceDigest: $verified['sourceDigest'],
        );

        $pointList = $reader->handle(
            $scope,
            $viewer,
            new PointSelection(
                cityId: (string) ($snapData['collection']['cityId'] ?? 'c1'),
                limit: max(1, count($confirmed->items), (int) ($group['maxLimit'] ?? 1)),
                readerVersion: 2,
                snapshot: $confirmed,
                closedFields: array_values(array_map(
                    static fn (mixed $field): string => is_scalar($field) ? (string) $field : '',
                    is_array($group['closedFields'] ?? null) ? $group['closedFields'] : [],
                )),
            ),
        );

        return $pointList->items;
    }

    public function resolveLive(ExecutionContext $scope, Principal $viewer, Placement $placement, array $context): ?array
    {
        return null;
    }

    public function prepareSnapshot(ExecutionContext $scope, Principal $viewer, string $collection, ?Manifest $base): ?array
    {
        if (! function_exists('app') || ! app()->bound(PreparePointSnapshot::class)) {
            return null;
        }
        $city = $base?->snapshots[$collection]['collection']['cityId'] ?? 'c1';

        return app(PreparePointSnapshot::class)->handle($scope, $viewer, new CollectionKey($city))->toArray();
    }

    public function schemaDefaults(string $blockType): array
    {
        return ['limit' => 6];
    }
}
