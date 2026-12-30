<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Contracts;

use FlexCMS\Tenancy\DomainTrust\Data\ChallengeConsumption;
use FlexCMS\Tenancy\DomainTrust\Data\DomainChallengeBinding;
use FlexCMS\Tenancy\DomainTrust\Data\DomainChallengeDraft;
use FlexCMS\Tenancy\DomainTrust\Data\IssuedDomainChallenge;
use FlexCMS\Tenancy\DomainTrust\Data\ObservedDomainProof;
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
