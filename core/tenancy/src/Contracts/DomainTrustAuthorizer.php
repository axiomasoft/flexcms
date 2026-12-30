<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Contracts;

use FlexCMS\Tenancy\DomainTrust\Data\DomainTrustActor;
use FlexCMS\Tenancy\DomainTrust\Data\NormalizedHost;
use FlexCMS\Tenancy\DomainTrust\Enums\DomainTrustOperation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DomainTrustAuthorizer
{
    public function assertAllowed(
        DomainTrustActor $actor,
        DomainTrustOperation $operation,
        string $accountId,
        NormalizedHost $host,
    ): void;
}
