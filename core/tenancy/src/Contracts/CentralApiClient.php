<?php

declare(strict_types=1);

namespace Flex\Tenancy\Contracts;

use Flex\Tenancy\Membership\Data\MembershipQuery;
use Flex\Tenancy\Membership\Data\MembershipSnapshot;
use Flex\Tenancy\Membership\Data\RevokeMembershipReceipt;
use Flex\Tenancy\Membership\Data\RevokeMembershipRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CentralApiClient
{
    public function revokeMembership(RevokeMembershipRequest $request): RevokeMembershipReceipt;

    public function membershipFor(MembershipQuery $query): MembershipSnapshot;
}
