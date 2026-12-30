<?php

declare(strict_types=1);

namespace FlexCMS\Site\Adapters;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Setup\Contracts\SiteDirectoryPort;
use FlexCMS\Site\Capabilities\SiteCapabilities;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Models\SiteBinding;
use FlexCMS\Site\SiteModule;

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

    public function ensureDefaultSite(string $installationId, string $siteId, string $bindingId, string $domain): void
    {
        Site::query()->firstOrCreate(
            ['installation_id' => $installationId, 'site_id' => $siteId],
            [
                'app_id' => ExecutionContext::defaultAppIdForInstallation($installationId),
                'slug' => 'default',
                'title' => $domain,
                'default_locale' => 'ru',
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
