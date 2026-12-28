<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Narrow port for verifying external typed collection snapshots (e.g. Studio Pickup) during PreparePublication & Publish.
 */
interface SnapshotVerifier
{
    /**
     * Confirms a previously prepared snapshot digest under owner locks inside the Publish transaction.
     *
     * @param  array<string, mixed>  $snapshotData
     * @return array{status: string, reason?: string, actualDigest?: string}
     */
    public function confirm(SiteScope $scope, Viewer $viewer, string $collectionName, array $snapshotData): array;
}
