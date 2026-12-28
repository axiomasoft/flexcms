<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Contracts;

use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;

/**
 * Public repository contract over `mga_grants` and `mga_sources`, preventing
 * cross-package direct SQL and `Internal\Grants` imports.
 */
interface MediaGrantRepository
{
    public function profile(): string;

    /** @return array{0: object, 1: object} */
    public function pair(SiteScope $site, GrantRef $ref, ?bool $exclusive = null): array;

    public function allowed(SiteScope $site, object $source, object $grant): void;

    public function isPublishedGrantActive(
        SiteScope $scope,
        string $grantId,
        int $version,
        string $fileRef,
        string $useId,
        ?ConnectionInterface $connection = null,
    ): bool;

    public function revokeUse(
        ConnectionInterface $app,
        string $siteId,
        string $useId,
        string $changeId,
        int $position,
    ): int;

    public function revokeSource(
        ConnectionInterface $app,
        string $siteId,
        string $fileRef,
        string $changeId,
        int $position,
    ): int;
}
