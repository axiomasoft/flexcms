<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Internal;

use FlexCMS\Sites\Contracts\SiteDirectory;
use FlexCMS\Sites\SiteKey;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final readonly class StoredSiteDirectory implements SiteDirectory
{
    public function canonicalDomain(SiteScope $scope, ?ConnectionInterface $connection = null): ?string
    {
        $db = $connection ?? DB::connection();
        $row = $db->table('sit_sites')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->first(['canonical_domain']);

        return ($row !== null && is_string($row->canonical_domain) && $row->canonical_domain !== '')
            ? $row->canonical_domain
            : null;
    }

    public function domainHosts(SiteScope $scope, ?ConnectionInterface $connection = null): array
    {
        $db = $connection ?? DB::connection();
        $rows = $db->table('sit_domains')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->pluck('host')
            ->all();

        return array_values(array_filter($rows, is_string(...)));
    }

    public function findActiveSiteKeyByHost(string $host, ?ConnectionInterface $connection = null): ?SiteKey
    {
        $db = $connection ?? DB::connection();
        $row = $db->table('sit_domains as d')
            ->join('sit_sites as s', static function (JoinClause $join): void {
                $join->on('s.installation_id', '=', 'd.installation_id')
                    ->on('s.site_id', '=', 'd.site_id');
            })
            ->where('d.host', strtolower(trim($host)))
            ->whereNull('s.workspace_id')
            ->where('s.active', true)
            ->first(['d.installation_id', 'd.site_id']);

        if ($row === null || ! is_string($row->installation_id) || ! is_string($row->site_id)) {
            return null;
        }

        return new SiteKey($row->installation_id, $row->site_id);
    }

    public function lockSiteShared(SiteScope $scope, ?ConnectionInterface $connection = null): void
    {
        $db = $connection ?? DB::connection();
        $db->table('sit_sites')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->sharedLock()
            ->first(['site_id']);
    }

    public function lockSiteExclusive(SiteScope $scope, ?ConnectionInterface $connection = null): void
    {
        $db = $connection ?? DB::connection();
        $db->table('sit_sites')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->lockForUpdate()
            ->first(['site_id']);
    }
}
