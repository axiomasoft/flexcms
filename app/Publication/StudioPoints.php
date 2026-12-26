<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Support\SnapshotNormalizer;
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
 * Verifies BOTH the full snapshot payload contents against its declared sourceDigest AND live owner state (T11-R1-07).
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
        try {
            $verified = SnapshotNormalizer::verifyAndNormalize($scope, $snapshotData, $collectionName);
        } catch (PublicationException $e) {
            return [
                'status' => $e->httpStatus === 403 ? 'denied' : 'source_changed',
                'reason' => $e->errorCode,
                'actualDigest' => is_string($e->details['actualDigest'] ?? null) ? $e->details['actualDigest'] : '',
            ];
        }

        $check = $this->confirmPointSnapshot->handle(
            $scope,
            $viewer,
            new ExpectedSourceDigest($verified['collectionKey'], $verified['sourceDigest']),
        );

        $result = ['status' => $check->status];
        if ($check->reason !== null) {
            $result['reason'] = $check->reason;
        }
        if ($check->actualDigest !== null) {
            $result['actualDigest'] = $check->actualDigest;
        }

        return $result;
    }

    public function read(SiteScope $scope, Viewer $viewer, PointSelection $selection): PointList
    {
        return $this->listPickupPoints->handle($scope, $viewer, $selection);
    }
}
