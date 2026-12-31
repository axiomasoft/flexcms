<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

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
    public function confirm(ExecutionContext $scope, Principal $viewer, string $collectionName, array $snapshotData): array;
}
