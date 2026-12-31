<?php

declare(strict_types=1);

namespace Flex\Publication\Support;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Internal\SnapshotNormalizer as InternalSnapshotNormalizer;

/**
 * Public facade for snapshot normalization/verification, preventing external
 * packages and host code from importing `Publication\Internal\SnapshotNormalizer`.
 */
final class SnapshotNormalizer
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function verifyAndNormalize(ExecutionContext $scope, array $snapshot, string $expectedCollection = ''): array
    {
        return InternalSnapshotNormalizer::verifyAndNormalize($scope, $snapshot, $expectedCollection);
    }
}
