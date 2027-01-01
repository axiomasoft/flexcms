<?php

declare(strict_types=1);

namespace Flex\Foundation\Context;

use Closure;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ProviderEffectRecovery;
use Flex\Foundation\Context\Contracts\ScopeAdmission;
use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\AttemptEvidence;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\ProviderEffectRef;
use Flex\Foundation\Context\Data\ProviderObservation;
use Flex\Foundation\Context\Enums\ProviderObservationKind;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Laravel\ReferenceWrites;

/** Coordinates the control ledger with the module that owns the delivery row. */
final readonly class ProviderDelivery
{
    public function __construct(
        private ProviderEffectLedger $ledger,
        private ProviderEffectRecovery $recovery,
        private ScopeAdmission $admission,
    ) {}

    public function recover(ProviderEffectRef $effect): bool
    {
        return $this->recovery->recover($effect);
    }

    /** @param Closure(string): bool $start Atomically attach the ticket to the still-owned lease. */
    public function start(DataScope $scope, ProviderAttempt $attempt, string $producer, Closure $start): ?AdmissionTicket
    {
        $effect = $attempt->effect;
        $prior = $this->ledger->inspect($effect);
        if ($prior !== null && $prior->state !== 'reconciled' && ! $this->recover($effect)) {
            return null;
        }

        $ticket = ReferenceWrites::reserveEffect($scope, $attempt, $producer, $this->ledger);
        if ($start($ticket->id)) {
            return $ticket;
        }

        // A lost claim proves that this attempt never reached the transport.
        $this->ledger->observe($ticket, new ProviderObservation(
            ProviderObservationKind::Absent, 'owner-send-not-started', $effect->owner,
        ));
        $this->recover($effect);

        return null;
    }

    /** @param Closure(): bool $complete Persist the result only while the owner still holds the lease. */
    public function finish(AdmissionTicket $ticket, ProviderObservation $observation, string $reference, Closure $complete): void
    {
        // Keep the receipt even when the owner cannot commit. Recovery must see it before any retry.
        $this->ledger->observe($ticket, $observation);
        if ($complete()) {
            $this->admission->settle($ticket, new AttemptEvidence(
                $observation->kind === ProviderObservationKind::Unknown ? 'unknown' : 'reconciled',
                $reference,
            ));
        }
    }
}
