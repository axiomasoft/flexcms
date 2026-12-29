<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use FlexCMS\Sites\SiteScope;
use Illuminate\Support\Facades\DB;

/**
 * Persists site-to-Chatom space bindings in `cht_site_spaces`.
 */
final class SiteSpaceRepository
{
    public function findSpaceKey(SiteScope $scope): ?string
    {
        $row = DB::table('cht_site_spaces')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('account_id', $scope->accountId)
            ->first(['space_key']);

        return $row !== null && is_string($row->space_key) ? $row->space_key : null;
    }

    public function bindSpace(SiteScope $scope, string $spaceKey, string $status = 'active'): void
    {
        $now = now();
        DB::table('cht_site_spaces')->updateOrInsert(
            [
                'installation_id' => $scope->installationId,
                'site_id' => $scope->siteId,
                'account_id' => $scope->accountId,
            ],
            [
                'space_key' => $spaceKey,
                'status' => $status,
                'updated_at' => $now,
                'created_at' => $now,
            ],
        );
    }

    public function ensureSpace(SiteScope $scope): string
    {
        $existing = $this->findSpaceKey($scope);
        if ($existing !== null) {
            return $existing;
        }

        $spaceKey = SiteChatContext::fromSiteScope($scope)->spaceKey();
        $this->bindSpace($scope, $spaceKey);

        return $spaceKey;
    }
}
