<?php

declare(strict_types=1);

namespace Flex\Media\Delivery;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Site\Contracts\SiteDirectory;
use Flex\Site\Models\Site;
use Tenant\Enums\IsolationMode;

final readonly class SiteDirectoryContextResolver implements MediaSiteContextResolver
{
    public function __construct(
        private SiteDirectory $sites,
        private string $installationId,
        private string $restoreEpoch,
    ) {}

    public function resolveByHandle(string $siteHandle): ?ExecutionContext
    {
        if ($this->installationId === '') {
            return null;
        }
        $site = $this->sites->findByHandle($this->installationId, $siteHandle);
        if (! $site instanceof Site || ! $site->is_active) {
            return null;
        }

        $appId = is_string($site->app_id ?? null) && $site->app_id !== ''
            ? $site->app_id
            : ExecutionContext::defaultAppIdForInstallation($site->installation_id);

        return new ExecutionContext(
            installationId: $site->installation_id,
            tenantId: $site->account_id,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($site->account_id, 'site', $site->site_id),
            locale: $site->default_locale,
            channel: 'web',
            restoreEpoch: $this->restoreEpoch,
            appId: $appId,
        );
    }
}
