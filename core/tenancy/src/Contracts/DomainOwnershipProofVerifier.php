<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Contracts;

use FlexCMS\Tenancy\DomainTrust\Data\NormalizedHost;
use FlexCMS\Tenancy\DomainTrust\Data\ObservedDomainProof;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DomainOwnershipProofVerifier
{
    public function observe(NormalizedHost $host): ObservedDomainProof;
}
