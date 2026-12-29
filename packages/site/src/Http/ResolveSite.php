<?php

declare(strict_types=1);

namespace FlexCMS\Site\Http;

use FlexCMS\Site\Data\BindingMatch;
use FlexCMS\Site\Exceptions\MisdirectedHostException;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Models\SiteBinding;
use Illuminate\Database\DatabaseManager;

/**
 * Resolves incoming (host, path) to a Site via Longest-Specific-Match on `site_bindings`.
 * Never falls back to a primary site: 0 matches always raises HTTP 421 (`misdirected_host`).
 */
final readonly class ResolveSite
{
    public function __construct(
        private DatabaseManager $db,
    ) {}

    public function resolve(string $installationId, string $rawHost, string $rawPath = '/'): BindingMatch
    {
        $host = HostNormalizer::normalizeHost($rawHost);
        $path = HostNormalizer::normalizePath($rawPath);

        $row = $this->db->connection()->selectOne(
            <<<'SQL'
            SELECT b.site_id, b.binding_id, b.host, b.path_prefix, b.locale, s.default_locale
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

        if (! is_object($row)
            || ! is_string($row->site_id ?? null)
            || ! is_string($row->binding_id ?? null)
            || ! is_string($row->host ?? null)
            || ! is_string($row->path_prefix ?? null)
            || ! is_string($row->default_locale ?? null)) {
            throw new MisdirectedHostException("No active site binding matches host '{$host}' and path '{$path}'.");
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
        );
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
