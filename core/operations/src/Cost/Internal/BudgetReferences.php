<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Cost\Internal;

use FlexCMS\Foundation\Context\Contracts\DataScopeFactory;
use FlexCMS\Foundation\Context\Contracts\ProviderEffectLedger;
use FlexCMS\Foundation\Context\Contracts\ScopeAdmission;
use FlexCMS\Foundation\Context\Data\AdmissionTicket;
use FlexCMS\Foundation\Context\Data\AttemptEvidence;
use FlexCMS\Foundation\Context\Data\ProviderAttempt;
use FlexCMS\Foundation\Context\Data\ProviderEffectRef;
use FlexCMS\Foundation\Context\Data\ProviderObservation;
use FlexCMS\Foundation\Context\Enums\ProviderObservationKind;
use FlexCMS\Foundation\Foundation\Contracts\ReferenceAdmission;
use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use FlexCMS\Operations\Bulk\Laravel\BulkReferences;
use FlexCMS\Operations\Cost\Data\BudgetScope;
use FlexCMS\Operations\Cost\Data\EstimatedCost;
use FlexCMS\Operations\Cost\Exceptions\BudgetStoreUnavailable;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class BudgetReferences
{
    private const string OWNER = 'flexcms/operations';

    public function __construct(
        private DataScopeFactory $scopes,
        private ReferenceAdmission $admission,
        private ProviderEffectLedger $effects,
        private ScopeAdmission $tickets,
        private ClockInterface $clock,
    ) {}

    public function admit(OperationInvocation $invocation, SqlOperationBudget $budget, BudgetScope $budgetScope, EstimatedCost $cost, string $id): AdmissionTicket
    {
        $scope = $this->scopes->forCurrentPrincipal($invocation->context->tenant());
        $effect = new ProviderEffectRef(accountId: $scope->accountId, accountIncarnation: $scope->accountIncarnation, workspaceId: $scope->workspaceId, owner: self::OWNER, providerNamespace: 'budget-reservation', effectKey: $id);
        $digest = hash('sha256', json_encode([$id, $budgetScope, $cost], JSON_THROW_ON_ERROR));
        $previous = $this->effects->inspect($effect);

        if ($previous !== null) {
            if (get_object_vars($previous->ticket->scope) !== get_object_vars($scope) || ! hash_equals($previous->digest, $digest)
                || in_array($previous->state, ['conflicting', 'isolated'], true)) {
                throw new BudgetStoreUnavailable;
            }

            if ($budget->provesHold(scope: $budgetScope, cost: $cost, id: $id)) {
                return $previous->ticket;
            }

            if ($previous->observation?->kind === ProviderObservationKind::Confirmed) {
                throw new BudgetStoreUnavailable;
            }
            $this->record(ticket: $previous->ticket, kind: ProviderObservationKind::Absent, id: $id);
        }

        $targets = [new ModuleRef($invocation->operation->module)];

        if ($invocation->bulk !== null) {
            array_push($targets, ...BulkReferences::targets($invocation->bulk));
        }

        $attempt = ($previous?->ticket->key->attempt ?? 0) + 1;

        return $this->admission->reserve($scope, new ProviderAttempt(
            effect: $effect, ownerRef: $id, claimToken: $id.':'.$attempt, attempt: $attempt, deadline: $this->clock->now()->modify('+30 seconds'), digest: $digest,
        ), new ModuleRef(self::OWNER), ...$targets);
    }

    public function record(AdmissionTicket $ticket, ProviderObservationKind $kind, string $id): void
    {
        $this->effects->observe(ticket: $ticket, observation: new ProviderObservation(kind: $kind, reference: $id, observer: self::OWNER));
        $this->tickets->settle(ticket: $ticket, evidence: new AttemptEvidence(outcome: 'reconciled', reference: $id));
    }
}
