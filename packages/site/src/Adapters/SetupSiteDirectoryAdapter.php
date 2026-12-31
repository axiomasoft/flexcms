<?php

declare(strict_types=1);

namespace Flex\Site\Adapters;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Setup\Contracts\SiteDirectoryPort;
use Flex\Site\Capabilities\SiteCapabilities;
use Flex\Site\Models\Site;
use Flex\Site\Models\SiteBinding;
use Flex\Site\SiteModule;

final readonly class SetupSiteDirectoryAdapter implements SiteDirectoryPort
{
    public function __construct(
        private SiteCapabilities $capabilities,
    ) {}

    public function moduleName(): string
    {
        return SiteModule::NAME;
    }

    /** @return class-string */
    public function moduleClass(): string
    {
        return SiteModule::class;
    }

    public function hasCapability(string $capability): bool
    {
        return $this->capabilities->has($capability);
    }

    public function ensureDefaultSite(string $installationId, string $siteId, string $bindingId, string $domain, ?string $accountId = null): void
    {
        Site::query()->firstOrCreate(
            ['installation_id' => $installationId, 'site_id' => $siteId],
            [
                'app_id' => ExecutionContext::defaultAppIdForInstallation($installationId),
                'account_id' => $accountId ?? 'main',
                'handle' => 'main',
                'title' => $domain,
                'default_locale' => 'ru',
                'enabled_locales' => ['ru'],
                'is_active' => true,
            ],
        );
        SiteBinding::query()->firstOrCreate(
            ['installation_id' => $installationId, 'host' => $domain],
            [
                'binding_id' => $bindingId,
                'site_id' => $siteId,
                'path_prefix' => '/',
                'locale' => 'ru',
                'is_canonical' => true,
                'is_active' => true,
            ],
        );
    }

    public function verifyDefaultSite(string $domain): bool
    {
        return Site::query()->getQuery()->count() === 1
            && SiteBinding::query()->getQuery()->count() === 1
            && SiteBinding::query()->where('host', $domain)->getQuery()->exists();
    }
}
