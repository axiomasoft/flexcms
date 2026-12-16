<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\ConfirmPointSnapshot;
use Studio\Pickup\Queries\ExpectedSourceDigest;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointList;
use Studio\Pickup\Queries\PointSelection;
use Studio\Pickup\Queries\PreparePointSnapshot;
use Studio\Pickup\Queries\RecordSnapshot;

/**
 * Host adapter connecting CMS Publication to Studio Pickup (T07/T12) without coupling Publication to Studio tables.
 */
final readonly class StudioPoints implements SnapshotVerifier
{
    public function __construct(
        private PreparePointSnapshot $preparePointSnapshot,
        private ConfirmPointSnapshot $confirmPointSnapshot,
        private ListPickupPoints $listPickupPoints,
    ) {}

    public function prepare(SiteScope $scope, Viewer $viewer, CollectionKey $key, string $revision = 'draft'): RecordSnapshot
    {
        return $this->preparePointSnapshot->handle($scope, $viewer, $key, $revision);
    }

    public function confirm(SiteScope $scope, Viewer $viewer, string $collectionName, array $snapshotData): array
    {
        if (($snapshotData['siteId'] ?? null) !== $scope->siteId || ($snapshotData['installationId'] ?? null) !== $scope->installationId) {
            return ['status' => 'denied', 'reason' => 'site_mismatch'];
        }
        $col = is_array($snapshotData['collection'] ?? null) ? $snapshotData['collection'] : [];
        $key = new CollectionKey(
            cityId: (string) ($col['cityId'] ?? ''),
            limit: (int) ($col['limit'] ?? 12),
            afterId: isset($col['afterId']) && is_string($col['afterId']) ? $col['afterId'] : null,
            schemaVersion: (int) ($snapshotData['schemaVersion'] ?? 1),
        );
        $expectedDigest = (string) ($snapshotData['sourceDigest'] ?? '');
        if ($expectedDigest === '') {
            return ['status' => 'source_changed', 'reason' => 'missing_digest'];
        }

        $check = $this->confirmPointSnapshot->handle(
            $scope,
            $viewer,
            new ExpectedSourceDigest($key, $expectedDigest),
        );

        return [
            'status' => $check->status,
            'reason' => $check->reason,
            'actualDigest' => $check->actualDigest,
        ];
    }

    public function read(SiteScope $scope, Viewer $viewer, PointSelection $selection): PointList
    {
        return $this->listPickupPoints->handle($scope, $viewer, $selection);
    }
}
