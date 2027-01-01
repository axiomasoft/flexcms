<?php

declare(strict_types=1);

namespace Flex\Site\AzGuard;

use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Scopes\ScopesPlugin;
use Flex\Identity\Contracts\AdminPanelPluginContributor;
use Flex\Site\Scopes\SiteAssignmentScope;
use Flex\Site\Scopes\SiteMembership;

final readonly class SiteAdminPanelPluginContributor implements AdminPanelPluginContributor
{
    public function __construct(private SiteAssignmentScope $sites) {}

    /** @return list<Plugin> */
    public function plugins(): array
    {
        return [
            ScopesPlugin::required($this->sites)->requireMembership(SiteMembership::class),
        ];
    }
}
