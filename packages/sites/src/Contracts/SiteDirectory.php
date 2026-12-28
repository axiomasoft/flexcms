<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Contracts;

use FlexCMS\Sites\SiteKey;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;

/**
 * Public read and lock contract over `sit_sites` and `sit_domains`, preventing
 * cross-package direct SQL against Sites-owned tables.
 */
interface SiteDirectory
{
    public function canonicalDomain(SiteScope $scope, ?ConnectionInterface $connection = null): ?string;

    /** @return list<string> */
    public function domainHosts(SiteScope $scope, ?ConnectionInterface $connection = null): array;

    public function findActiveSiteKeyByHost(string $host, ?ConnectionInterface $connection = null): ?SiteKey;

    public function lockSiteShared(SiteScope $scope, ?ConnectionInterface $connection = null): void;

    public function lockSiteExclusive(SiteScope $scope, ?ConnectionInterface $connection = null): void;
}
