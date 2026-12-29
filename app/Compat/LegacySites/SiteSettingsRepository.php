<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Illuminate\Support\Facades\DB;

/**
 * Persistence adapter over `sit_site_settings` for site-scoped metadata
 * (siteName, tagline, defaultMetaDescription, footerText, defaultTheme, etc.).
 */
final class SiteSettingsRepository
{
    public function get(SiteScope $scope, string $key, mixed $default = null): mixed
    {
        $row = DB::table('sit_site_settings')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('setting_key', $key)
            ->first(['setting_value']);

        if ($row === null || ! is_string($row->setting_value)) {
            return $default;
        }

        return json_decode($row->setting_value, true);
    }

    /** @return array<string, mixed> */
    public function all(SiteScope $scope): array
    {
        $rows = DB::table('sit_site_settings')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->orderBy('setting_key')
            ->get(['setting_key', 'setting_value']);

        $out = [];
        foreach ($rows as $row) {
            if (is_string($row->setting_key) && is_string($row->setting_value)) {
                $out[$row->setting_key] = json_decode($row->setting_value, true);
            }
        }

        return $out;
    }

    public function set(SiteScope $scope, string $key, mixed $value): void
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        DB::table('sit_site_settings')->updateOrInsert(
            [
                'installation_id' => $scope->installationId,
                'site_id' => $scope->siteId,
                'setting_key' => $key,
            ],
            [
                'setting_value' => $encoded,
                'updated_at' => now(),
            ],
        );
    }

    /** @param array<string, mixed> $values */
    public function setMany(SiteScope $scope, array $values): void
    {
        foreach ($values as $key => $value) {
            $this->set($scope, $key, $value);
        }
    }
}
