<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Contracts;

use FlexCMS\Tenancy\Membership\Data\MembershipQuery;
use FlexCMS\Tenancy\Membership\Data\MembershipSnapshot;
use FlexCMS\Tenancy\Membership\Data\RevokeMembershipReceipt;
use FlexCMS\Tenancy\Membership\Data\RevokeMembershipRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CentralApiClient
{
    public function revokeMembership(RevokeMembershipRequest $request): RevokeMembershipReceipt;

    public function membershipFor(MembershipQuery $query): MembershipSnapshot;
}
