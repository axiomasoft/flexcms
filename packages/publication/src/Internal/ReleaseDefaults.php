<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Render\Data\BlockRegistry;
use Flex\Site\Contracts\SiteDirectory;
use Flex\Site\Exceptions\MisdirectedHostException;
use Flex\Site\Http\ResolveSite;
use Flex\Site\Models\Site;
use Flex\Site\Models\SiteBinding;

/**
 * Settings that a change set does not name. Theme and block release stay as in the active release;
 * domain and locales follow the site so changes ship with the next immutable release.
 */
final readonly class ReleaseDefaults
{
    public function __construct(
        private BlockRegistry $registry,
        private SiteDirectory $sites,
        private ResolveSite $hosts,
    ) {}

    public function theme(?Manifest $active): string
    {
        if ($active instanceof Manifest && $active->theme !== '') {
            return $active->theme;
        }

        return isset($this->registry->themes['agency']) ? 'agency' : (string) array_key_first($this->registry->themes);
    }

    public function release(?Manifest $active): string
    {
        return $active instanceof Manifest && $active->release !== '' ? $active->release : $this->registry->releaseId;
    }

    /**
     * Resolves and validates canonical domain, supported locales, and default locale for a
     * single PrepareRelease call while querying `site_sites` and `site_bindings` at most once.
     *
     * @param  list<string>  $requestedLocales
     * @return array{canonicalDomain: string, supportedLocales: non-empty-list<string>, defaultLocale: string}
     */
    public function resolveForPrepare(
        ExecutionContext $scope,
        ?Manifest $active,
        ?string $requestedCanonicalDomain,
        array $requestedLocales,
        ?string $requestedDefaultLocale,
        string $purpose,
    ): array {
        $site = $this->site($scope);
        $binding = $site instanceof Site && ($requestedCanonicalDomain === null || $purpose === 'publish')
            ? $this->canonicalBindingOrNull($site)
            : null;

        $canonicalDomain = $requestedCanonicalDomain !== null
            ? self::normalizeDomain($requestedCanonicalDomain)
            : $this->canonicalDomainFrom($binding, $active);

        $requestedNormalized = $requestedLocales !== [] ? self::normalizeLocales($requestedLocales) : [];
        $supportedLocales = $requestedNormalized !== []
            ? $requestedNormalized
            : $this->localesFrom($scope, $site, $active);

        $effectiveLocale = $requestedDefaultLocale !== null
            ? self::normalizeLocale($requestedDefaultLocale)
            : $this->defaultLocaleFrom($scope, $site, $active);

        if (! in_array($effectiveLocale, $supportedLocales, true)) {
            throw new PublicationException(
                'default_locale_not_enabled',
                422,
                "Default locale '{$effectiveLocale}' must be included in enabled locales.",
                ['defaultLocale' => $effectiveLocale, 'supportedLocales' => $supportedLocales],
            );
        }

        if ($purpose === 'publish' && $site instanceof Site) {
            $this->assertSiteSettings($site, $binding, $supportedLocales);
        } elseif ($purpose === 'rollback' && $site instanceof Site) {
            $this->assertRollbackDomainActiveFor($scope, $canonicalDomain);
        }

        return [
            'canonicalDomain' => $canonicalDomain,
            'supportedLocales' => $supportedLocales,
            'defaultLocale' => $effectiveLocale,
        ];
    }

    public function defaultLocale(ExecutionContext $scope, ?Manifest $active): string
    {
        return $this->defaultLocaleFrom($scope, $this->site($scope), $active);
    }

    /** @return non-empty-list<string> */
    public function locales(ExecutionContext $scope, ?Manifest $active): array
    {
        return $this->localesFrom($scope, $this->site($scope), $active);
    }

    public function canonicalDomain(ExecutionContext $scope, ?Manifest $active): string
    {
        $site = $this->site($scope);
        $binding = $site instanceof Site ? $this->canonicalBindingOrNull($site) : null;

        return $this->canonicalDomainFrom($binding, $active);
    }

    /**
     * Validates site-level constraints for ordinary publications even when the caller supplies
     * explicit canonicalDomain or supportedLocales in ChangeSet.
     *
     * @param  list<string>  $supportedLocales
     */
    public function assertSiteSettingsForPublish(ExecutionContext $scope, string $canonicalDomain, array $supportedLocales): void
    {
        $site = $this->site($scope);
        if (! $site instanceof Site) {
            return;
        }

        $this->assertSiteSettings($site, $this->canonicalBindingOrNull($site), $supportedLocales);
    }

    /**
     * Ensures rollback cannot point canonical traffic to a host without an active root binding.
     */
    public function assertRollbackDomainActive(ExecutionContext $scope, string $canonicalDomain): void
    {
        if (! $this->site($scope) instanceof Site) {
            return;
        }

        $this->assertRollbackDomainActiveFor($scope, $canonicalDomain);
    }

    /**
     * Compares current site domain and enabled locales against the active release manifest.
     * Never mutates state.
     *
     * @return array{
     *     hasChanges: bool,
     *     domain: ?array{from: string, to: string},
     *     localesAdded: list<string>,
     *     localesRemoved: list<string>,
     *     error: ?string,
     * }
     */
    public function pendingSiteChanges(ExecutionContext $scope, ?Manifest $active): array
    {
        $site = $this->site($scope);
        $error = null;
        $nextDomain = null;
        $domainChange = null;
        $nextLocales = null;

        if ($site instanceof Site) {
            try {
                $binding = $this->hosts->canonicalBinding($site);
                if ($binding->path_prefix !== '/') {
                    $error = 'canonical_path_prefix_unsupported';
                } else {
                    $nextDomain = self::normalizeDomain($binding->host);
                }
            } catch (MisdirectedHostException) {
                $error = 'canonical_domain_missing';
            } catch (PublicationException $e) {
                $error = $e->errorCode;
            }

            try {
                $nextLocales = self::normalizeLocales($site->enabled_locales);
            } catch (PublicationException $e) {
                $error ??= $e->errorCode;
            }
        }

        if (! $active instanceof Manifest) {
            return [
                'hasChanges' => $error !== null,
                'domain' => null,
                'localesAdded' => [],
                'localesRemoved' => [],
                'error' => $error,
            ];
        }

        if ($nextDomain !== null) {
            $activeDomain = $active->canonicalDomain !== '' ? self::normalizeDomain($active->canonicalDomain) : '';
            if ($activeDomain !== '' && $nextDomain !== $activeDomain) {
                $domainChange = ['from' => $activeDomain, 'to' => $nextDomain];
            }
        }

        $localesAdded = [];
        $localesRemoved = [];
        if ($nextLocales !== null && $nextLocales !== []) {
            $activeLocales = self::normalizeLocales($active->supportedLocales);
            $localesAdded = array_values(array_diff($nextLocales, $activeLocales));
            $localesRemoved = array_values(array_diff($activeLocales, $nextLocales));
        }

        return [
            'hasChanges' => $domainChange !== null || $localesAdded !== [] || $localesRemoved !== [] || $error !== null,
            'domain' => $domainChange,
            'localesAdded' => $localesAdded,
            'localesRemoved' => $localesRemoved,
            'error' => $error,
        ];
    }

    public static function normalizeLocale(mixed $value): string
    {
        if (! is_string($value)) {
            throw new PublicationException('invalid_locale', 422, 'Locale must be a string.');
        }

        $trimmed = trim($value);
        if (preg_match('/\A([a-zA-Z]{2})(?:-([a-zA-Z]{2}))?\z/', $trimmed, $m) !== 1) {
            throw new PublicationException('invalid_locale', 422, "Invalid locale '{$trimmed}'.", ['locale' => $trimmed]);
        }

        $lang = strtolower($m[1]);
        $region = isset($m[2]) ? '-'.strtoupper($m[2]) : '';

        return $lang.$region;
    }

    /**
     * @param  array<mixed>  $locales
     * @return list<string>
     */
    public static function normalizeLocales(array $locales): array
    {
        $normalized = [];
        foreach ($locales as $locale) {
            $code = self::normalizeLocale($locale);
            if (! in_array($code, $normalized, true)) {
                $normalized[] = $code;
            }
        }

        return $normalized;
    }

    public static function normalizeDomain(string $domain): string
    {
        $cleaned = rtrim(strtolower(trim($domain)), './');
        if ($cleaned === '') {
            throw new PublicationException('canonical_domain_invalid', 422, 'Canonical domain must not be empty.');
        }
        if (str_contains($cleaned, '/')) {
            throw new PublicationException(
                'canonical_path_prefix_unsupported',
                422,
                "Canonical domain '{$domain}' must not contain a path prefix.",
                ['host' => $domain],
            );
        }
        if (preg_match('/\s/', $cleaned) === 1) {
            throw new PublicationException('canonical_domain_invalid', 422, "Canonical domain '{$domain}' contains whitespace.", ['host' => $domain]);
        }

        return $cleaned;
    }

    private function site(ExecutionContext $scope): ?Site
    {
        return $this->sites->findById($scope->installationId, $scope->scope->scopeId);
    }

    private function canonicalBindingOrNull(Site $site): ?SiteBinding
    {
        try {
            return $this->hosts->canonicalBinding($site);
        } catch (MisdirectedHostException) {
            return null;
        }
    }

    private function defaultLocaleFrom(ExecutionContext $scope, ?Site $site, ?Manifest $active): string
    {
        if ($site instanceof Site && $site->default_locale !== '') {
            return self::normalizeLocale($site->default_locale);
        }

        if ($active instanceof Manifest && $active->locale !== '') {
            return self::normalizeLocale($active->locale);
        }

        return self::normalizeLocale($scope->locale);
    }

    /** @return non-empty-list<string> */
    private function localesFrom(ExecutionContext $scope, ?Site $site, ?Manifest $active): array
    {
        $siteLocales = $site instanceof Site ? self::normalizeLocales($site->enabled_locales) : [];
        if ($siteLocales !== []) {
            return $siteLocales;
        }

        $activeLocales = $active instanceof Manifest ? self::normalizeLocales($active->supportedLocales) : [];

        return $activeLocales !== [] ? $activeLocales : [self::normalizeLocale($scope->locale)];
    }

    private function canonicalDomainFrom(?SiteBinding $binding, ?Manifest $active): string
    {
        if ($binding instanceof SiteBinding) {
            if ($binding->path_prefix !== '/') {
                throw new PublicationException(
                    'canonical_path_prefix_unsupported',
                    422,
                    "Canonical binding '{$binding->host}' uses path prefix '{$binding->path_prefix}'; only '/' is supported for publication.",
                    ['host' => $binding->host, 'pathPrefix' => $binding->path_prefix],
                );
            }

            return self::normalizeDomain($binding->host);
        }

        if ($active instanceof Manifest && $active->canonicalDomain !== '') {
            return self::normalizeDomain($active->canonicalDomain);
        }

        throw new PublicationException('canonical_domain_missing', 422, 'Assign an active canonical domain to the site before its first release.');
    }

    /** @param  list<string>  $supportedLocales */
    private function assertSiteSettings(Site $site, ?SiteBinding $binding, array $supportedLocales): void
    {
        if ($binding instanceof SiteBinding && $binding->path_prefix !== '/') {
            throw new PublicationException(
                'canonical_path_prefix_unsupported',
                422,
                "Canonical binding '{$binding->host}' uses path prefix '{$binding->path_prefix}'; only '/' is supported for publication.",
                ['host' => $binding->host, 'pathPrefix' => $binding->path_prefix],
            );
        }

        if ($site->enabled_locales !== []) {
            $siteLocales = self::normalizeLocales($site->enabled_locales);
            $disallowed = array_values(array_diff($supportedLocales, $siteLocales));
            if ($disallowed !== []) {
                sort($disallowed, SORT_STRING);
                throw new PublicationException(
                    'locale_not_enabled',
                    422,
                    sprintf('Locales (%s) are not enabled in site settings.', implode(', ', $disallowed)),
                    ['locales' => $disallowed, 'enabledLocales' => $siteLocales],
                );
            }
        }
    }

    private function assertRollbackDomainActiveFor(ExecutionContext $scope, string $canonicalDomain): void
    {
        $normalized = self::normalizeDomain($canonicalDomain);
        if (! $this->hosts->hasActiveRootBinding($scope->installationId, $scope->scope->scopeId, $normalized)) {
            throw new PublicationException(
                'rollback_domain_inactive',
                422,
                "Cannot roll back to domain '{$normalized}' because no active root ('/') binding exists for this site.",
                ['host' => $normalized],
            );
        }
    }
}
