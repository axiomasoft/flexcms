<?php

declare(strict_types=1);

namespace FlexCMS\Site\Http;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Site\Data\BindingMatch;
use FlexCMS\Site\Exceptions\MisdirectedHostException;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Models\SiteBinding;
use Illuminate\Database\DatabaseManager;

/**
 * Resolves incoming (host, path) to (App -> Site) via Longest-Specific-Match on `site_bindings`.
 * Never falls back to a primary site: 0 matches always raises HTTP 421 (`misdirected_host`).
 */
final readonly class ResolveSite
{
    public function __construct(
        private DatabaseManager $db,
    ) {}

    public function resolve(string $installationId, string $rawHost, string $rawPath = '/', ?string $appId = null): BindingMatch
    {
        $host = HostNormalizer::normalizeHost($rawHost);
        $path = HostNormalizer::normalizePath($rawPath);
        $conn = $this->db->connection();

        $hasAppIdColumn = $this->hasAppIdColumn();
        if ($appId !== null && $appId !== '' && $hasAppIdColumn) {
            $row = $conn->selectOne(
                <<<'SQL'
                SELECT b.site_id, b.binding_id, b.host, b.path_prefix, b.locale, s.default_locale, s.app_id
                  FROM site_bindings b
                  JOIN site_sites s
                    ON s.installation_id = b.installation_id AND s.site_id = b.site_id
                 WHERE b.installation_id = ?
                   AND s.app_id = ?
                   AND b.host = ?
                   AND b.is_active IS TRUE
                   AND s.is_active IS TRUE
                   AND (
                        b.path_prefix = '/'
                        OR ? = b.path_prefix
                        OR left(?, char_length(b.path_prefix) + 1) = b.path_prefix || '/'
                   )
                 ORDER BY char_length(b.path_prefix) DESC
                 LIMIT 1
                SQL,
                [$installationId, $appId, $host, $path, $path],
            );
        } else {
            $selectAppId = $hasAppIdColumn ? ', s.app_id' : '';
            $row = $conn->selectOne(
                <<<SQL
                SELECT b.site_id, b.binding_id, b.host, b.path_prefix, b.locale, s.default_locale{$selectAppId}
                  FROM site_bindings b
                  JOIN site_sites s
                    ON s.installation_id = b.installation_id AND s.site_id = b.site_id
                 WHERE b.installation_id = ?
                   AND b.host = ?
                   AND b.is_active IS TRUE
                   AND s.is_active IS TRUE
                   AND (
                        b.path_prefix = '/'
                        OR ? = b.path_prefix
                        OR left(?, char_length(b.path_prefix) + 1) = b.path_prefix || '/'
                   )
                 ORDER BY char_length(b.path_prefix) DESC
                 LIMIT 1
                SQL,
                [$installationId, $host, $path, $path],
            );
        }

        if (! is_object($row)
            || ! is_string($row->site_id ?? null)
            || ! is_string($row->binding_id ?? null)
            || ! is_string($row->host ?? null)
            || ! is_string($row->path_prefix ?? null)
            || ! is_string($row->default_locale ?? null)) {
            throw new MisdirectedHostException("No active site binding matches host '{$host}' and path '{$path}'.");
        }

        $resolvedAppId = is_string($row->app_id ?? null) && $row->app_id !== ''
            ? $row->app_id
            : ($appId !== null && $appId !== '' ? $appId : ExecutionContext::defaultAppIdForInstallation($installationId));

        if ($appId !== null && $appId !== '' && $resolvedAppId !== $appId) {
            throw new MisdirectedHostException("Host '{$host}' does not belong to app '{$appId}'.");
        }

        $locale = is_string($row->locale ?? null) && $row->locale !== '' ? $row->locale : $row->default_locale;

        return new BindingMatch(
            installationId: $installationId,
            siteId: $row->site_id,
            bindingId: $row->binding_id,
            host: $row->host,
            pathPrefix: $row->path_prefix,
            locale: $locale,
            defaultLocale: $row->default_locale,
            appId: $resolvedAppId,
        );
    }

    private function hasAppIdColumn(): bool
    {
        $col = $this->db->connection()->selectOne(
            <<<'SQL'
            SELECT 1 AS ok
              FROM information_schema.columns
             WHERE table_schema = ANY (current_schemas(false))
               AND table_name = 'site_sites'
               AND column_name = 'app_id'
             LIMIT 1
            SQL,
        );

        return is_object($col);
    }

    /**
     * Generates canonical URL strictly from `site_bindings (is_canonical = true)`.
     * Never trusts raw `$_SERVER['HTTP_HOST']`.
     */
    public function canonicalUrl(Site $site, string $path = '/'): string
    {
        $binding = SiteBinding::query()
            ->where('installation_id', $site->installation_id)
            ->where('site_id', $site->site_id)
            ->where('is_canonical', true)
            ->where('is_active', true)
            ->first();

        if (! $binding instanceof SiteBinding) {
            throw new MisdirectedHostException("Site '{$site->site_id}' has no active canonical binding.");
        }

        $prefix = $binding->path_prefix === '/' ? '' : rtrim($binding->path_prefix, '/');
        $suffix = '/'.ltrim($path, '/');
        if ($suffix === '/' && $prefix !== '') {
            $suffix = '';
        }

        return 'https://'.$binding->host.$prefix.$suffix;
    }
}
