<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Site\Contracts\SiteDirectory;
use FlexCMS\Site\Models\Site;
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
