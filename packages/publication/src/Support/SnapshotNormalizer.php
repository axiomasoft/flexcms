<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Support;

use FlexCMS\Publication\Internal\SnapshotNormalizer as InternalSnapshotNormalizer;
use FlexCMS\Sites\SiteScope;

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
    public static function verifyAndNormalize(SiteScope $scope, array $snapshot, ?string $expectedCollection = null): array
    {
        return InternalSnapshotNormalizer::verifyAndNormalize($scope, $snapshot, $expectedCollection);
    }
}
