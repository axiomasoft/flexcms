<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Impersonation\Contracts;

use FlexCMS\Tenancy\Impersonation\Data\ClaimedGrant;
use FlexCMS\Tenancy\Impersonation\Data\GrantClaim;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ImpersonationGrantStore
{
    public function claim(GrantClaim $claim): ?ClaimedGrant;

    public function claimedReason(string $grantId): ?string;
}
