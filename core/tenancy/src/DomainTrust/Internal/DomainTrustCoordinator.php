<?php

declare(strict_types=1);

namespace Flex\Tenancy\DomainTrust\Internal;

use DateInterval;
use Flex\Tenancy\Contracts\DomainChallengeStore;
use Flex\Tenancy\Contracts\DomainOwnershipProofVerifier;
use Flex\Tenancy\Contracts\DomainTrustAuthorizer;
use Flex\Tenancy\Contracts\DomainTrustPolicy;
use Flex\Tenancy\DomainTrust\Data\DomainChallengeDraft;
use Flex\Tenancy\DomainTrust\Data\DomainTrustActor;
use Flex\Tenancy\DomainTrust\Data\DomainTrustTransition;
use Flex\Tenancy\DomainTrust\Data\IssuedDomainChallenge;
use Flex\Tenancy\DomainTrust\Enums\DomainTrustOperation;
use Flex\Tenancy\DomainTrust\Exceptions\DomainTrustDenied;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class DomainTrustCoordinator
{
    public function __construct(
        private DomainTrustPolicy $policy,
        private DomainChallengeStore $challengeStore,
        private DomainOwnershipProofVerifier $proofVerifier,
        private DomainTrustAuthorizer $authorizer,
        private DomainTrustStateWriter $stateWriter,
        private ClockInterface $clock,
        private int $challengeTtlSeconds,
    ) {}

    public function issue(DomainTrustActor $actor, string $accountId, string $host): IssuedDomainChallenge
    {
        $normalizedHost = $this->policy->normalize($host);
        $this->authorizer->assertAllowed(
            actor: $actor,
            operation: DomainTrustOperation::Issue,
            accountId: $accountId,
            host: $normalizedHost,
        );

        $generation = $this->stateWriter->generationFor(accountId: $accountId, host: $normalizedHost);
        $expiresAt = $this->clock->now()->add(new DateInterval('PT'.$this->challengeTtlSeconds.'S'));

        return $this->challengeStore->issue(new DomainChallengeDraft(
            accountId: $accountId,
            host: $normalizedHost,
            generation: $generation,
            expiresAt: $expiresAt,
        ));
    }

    public function verify(DomainTrustActor $actor, string $accountId, string $host): DomainTrustTransition
    {
        $normalizedHost = $this->policy->normalize($host);
        $this->authorizer->assertAllowed(
            actor: $actor,
            operation: DomainTrustOperation::Verify,
            accountId: $accountId,
            host: $normalizedHost,
        );

        $proof = $this->proofVerifier->observe($normalizedHost);

        if (! $this->policy->accepts(host: $normalizedHost, proof: $proof)) {
            throw new DomainTrustDenied('The ownership proof did not satisfy the policy.');
        }

        return $this->stateWriter->verify(
            accountId: $accountId,
            host: $normalizedHost,
            challengeStore: $this->challengeStore,
            proof: $proof,
        );
    }

    public function revoke(DomainTrustActor $actor, string $accountId, string $host): DomainTrustTransition
    {
        $normalizedHost = $this->policy->normalize($host);
        $this->authorizer->assertAllowed(
            actor: $actor,
            operation: DomainTrustOperation::Revoke,
            accountId: $accountId,
            host: $normalizedHost,
        );

        return $this->stateWriter->revoke(accountId: $accountId, host: $normalizedHost);
    }

    public function reassign(
        DomainTrustActor $actor,
        string $fromAccountId,
        string $toAccountId,
        string $host,
    ): DomainTrustTransition {
        $normalizedHost = $this->policy->normalize($host);
        $this->authorizer->assertAllowed(
            actor: $actor,
            operation: DomainTrustOperation::Reassign,
            accountId: $fromAccountId,
            host: $normalizedHost,
        );
        $this->authorizer->assertAllowed(
            actor: $actor,
            operation: DomainTrustOperation::Reassign,
            accountId: $toAccountId,
            host: $normalizedHost,
        );

        return $this->stateWriter->reassign(
            fromAccountId: $fromAccountId,
            toAccountId: $toAccountId,
            host: $normalizedHost,
        );
    }
}
