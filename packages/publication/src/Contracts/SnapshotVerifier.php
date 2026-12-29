<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

/**
 * Narrow port for verifying external typed collection snapshots during PrepareRelease & PublishRelease.
 */
interface SnapshotVerifier
{
    /**
     * Confirms a previously prepared snapshot digest under owner locks inside the Publish transaction.
     *
     * @param  array<string, mixed>  $snapshotData
     * @return array{status: string, reason?: string, actualDigest?: string}
     */
    public function confirm(object $scope, object $viewer, string $collectionName, array $snapshotData): array;
}
