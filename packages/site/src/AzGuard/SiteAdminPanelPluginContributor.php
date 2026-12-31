<?php

declare(strict_types=1);

namespace Flex\Site\AzGuard;

use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Scopes\ModelAssignmentScopeDefinition;
use AzGuard\Scopes\ScopesPlugin;
use Flex\Identity\Contracts\AdminPanelPluginContributor;
use Flex\Site\Models\Site;
use Flex\Site\Scopes\SiteMembership;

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
