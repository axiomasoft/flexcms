<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Closure;
use Flex\Identity\Models\StaffUser;
use Illuminate\Database\Connection;

final readonly class AdminOwnerGrant
{
    public function __construct(
        private AzGuard $azguard,
    ) {}

    /** @param Closure(Connection): void $work */
    public function transaction(Closure $work): void
    {
        $this->azguard->withinAuthorityTransaction('admin', $work);
    }

    public function grantSiteOwner(StaffUser $staff, string $siteId): void
    {
        $this->azguard->panel('admin')->for($staff)
            ->grantRole(OwnerRole::KEY, on: AssignmentScopeRef::of('site', $siteId));
    }
}
