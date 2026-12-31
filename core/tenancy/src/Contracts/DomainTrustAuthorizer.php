<?php

declare(strict_types=1);

namespace Flex\Tenancy\Contracts;

use Flex\Tenancy\DomainTrust\Data\DomainTrustActor;
use Flex\Tenancy\DomainTrust\Data\NormalizedHost;
use Flex\Tenancy\DomainTrust\Enums\DomainTrustOperation;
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
