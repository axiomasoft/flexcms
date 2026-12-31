<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Identity\Models\StaffUser;

final readonly class AdminOwnerGrant
{
    public function __construct(
        private AzGuard $azguard,
    ) {}

    public function grantSiteOwner(StaffUser $staff, string $siteId): void
    {
        $this->azguard->panel('admin')->for($staff)
            ->grantRole(OwnerRole::KEY, on: AssignmentScopeRef::of('site', $siteId));
    }
}
