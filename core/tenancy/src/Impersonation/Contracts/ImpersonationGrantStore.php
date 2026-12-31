<?php

declare(strict_types=1);

namespace Flex\Tenancy\Impersonation\Contracts;

use Flex\Tenancy\Impersonation\Data\ClaimedGrant;
use Flex\Tenancy\Impersonation\Data\GrantClaim;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ImpersonationGrantStore
{
    public function claim(GrantClaim $claim): ?ClaimedGrant;

    public function claimedReason(string $grantId): ?string;
}
