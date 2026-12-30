<?php

declare(strict_types=1);

namespace FlexCMS\Site\AzGuard;

use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Scopes\ModelAssignmentScopeDefinition;
use AzGuard\Scopes\ScopesPlugin;
use FlexCMS\Identity\Contracts\AdminPanelPluginContributor;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Scopes\SiteMembership;

final readonly class SiteAdminPanelPluginContributor implements AdminPanelPluginContributor
{
    /** @return list<Plugin> */
    public function plugins(): array
    {
        return [
            ScopesPlugin::required(
                ModelAssignmentScopeDefinition::make(Site::class, type: 'site'),
            )->requireMembership(SiteMembership::class),
        ];
    }
}
