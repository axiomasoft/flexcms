<?php

declare(strict_types=1);

use FlexCMS\Foundation\Context\ExecutionContext;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        $db = $this->db();
        if ($db->getDriverName() !== 'pgsql') {
            throw new LogicException('site_requires_pgsql');
        }

        $hasRtApps = $db->selectOne("SELECT to_regclass('rt_apps') AS rel");
        $rtAppsExists = is_object($hasRtApps) && is_string($hasRtApps->rel ?? null) && $hasRtApps->rel !== '';

        // Step 1: Ensure every installation present in site_sites has a default 'site' app in rt_apps.
        $installations = $db->table('site_sites')
            ->distinct()
            ->pluck('installation_id');

        foreach ($installations as $rawInstallId) {
            if (! is_string($rawInstallId) || $rawInstallId === '') {
                continue;
            }
            $defaultAppId = ExecutionContext::defaultAppIdForInstallation($rawInstallId);
            if ($rtAppsExists) {
                $db->statement(
                    <<<'SQL'
                    INSERT INTO rt_apps (installation_id, app_id, slug, title, isolation_mode)
                    VALUES (?, ?, 'site', 'Default Site App', 'single')
                    ON CONFLICT (installation_id, slug) DO NOTHING
                    SQL,
                    [$rawInstallId, $defaultAppId],
                );
            }
        }

        // Step 2: Add nullable app_id column (no cross-module FK).
        $db->statement('ALTER TABLE site_sites ADD COLUMN IF NOT EXISTS app_id uuid NULL');

        // Step 3: Backfill app_id from rt_apps (slug='site'), falling back to deterministic UUIDv5.
        if ($rtAppsExists) {
            $db->statement(<<<'SQL'
                UPDATE site_sites s
                   SET app_id = a.app_id
                  FROM rt_apps a
                 WHERE a.installation_id = s.installation_id
                   AND a.slug = 'site'
                   AND s.app_id IS NULL
                SQL);
        }

        $remaining = $db->table('site_sites')
            ->whereNull('app_id')
            ->distinct()
            ->pluck('installation_id');
        foreach ($remaining as $rawInstallId) {
            if (! is_string($rawInstallId) || $rawInstallId === '') {
                continue;
            }
            $db->table('site_sites')
                ->where('installation_id', $rawInstallId)
                ->whereNull('app_id')
                ->update(['app_id' => ExecutionContext::defaultAppIdForInstallation($rawInstallId)]);
        }

        // Step 4: Enforce NOT NULL after backfill.
        $db->statement('ALTER TABLE site_sites ALTER COLUMN app_id SET NOT NULL');

        // Step 5: Index (installation_id, app_id).
        $db->statement('CREATE INDEX IF NOT EXISTS site_sites_app_ix ON site_sites (installation_id, app_id)');
    }

    public function down(): void
    {
        $db = $this->db();
        $db->statement('DROP INDEX IF EXISTS site_sites_app_ix');
        $db->statement('ALTER TABLE site_sites DROP COLUMN IF EXISTS app_id');
    }
};
