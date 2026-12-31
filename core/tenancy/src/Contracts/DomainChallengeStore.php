<?php

declare(strict_types=1);

namespace Flex\Tenancy\Contracts;

use Flex\Tenancy\DomainTrust\Data\ChallengeConsumption;
use Flex\Tenancy\DomainTrust\Data\DomainChallengeBinding;
use Flex\Tenancy\DomainTrust\Data\DomainChallengeDraft;
use Flex\Tenancy\DomainTrust\Data\IssuedDomainChallenge;
use Flex\Tenancy\DomainTrust\Data\ObservedDomainProof;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DomainChallengeStore
{
    public function issue(DomainChallengeDraft $draft): IssuedDomainChallenge;

    public function consumeMatching(
        DomainChallengeBinding $binding,
        ObservedDomainProof $proof,
    ): ChallengeConsumption;
}
