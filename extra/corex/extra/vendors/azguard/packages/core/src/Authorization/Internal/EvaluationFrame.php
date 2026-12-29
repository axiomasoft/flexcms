<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Context\AssignmentScopePhase;
use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\PrimaryReadContext;
use AzGuard\Panels\Panel;
use AzGuard\Panels\Reads;
use AzGuard\Roles\BaseRole;
use AzGuard\Storage\Internal\AuthorityTransaction;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/** Immutable operation inputs; a contribution receives its own frame. */
#[Internal]
final readonly class EvaluationFrame implements EvaluationContext, PrimaryReadContext
{
    /** @param ?list<Grant> $matching `null` while a query is compiled: the set depends on the row, so it is not available
     * @param  array<string, StateToken>  $sourceStates
     */
    public function __construct(
        private Panel $selectedPanel,
        private AccessScope $selectedScope,
        private CodeStateToken|StateToken $token,
        private DateTimeImmutable $decisionNow,
        private ActorRef $selectedActor,
        private ?Model $subject = null,
        private ?Model $actorSubject = null,
        private ?object $selectedResource = null,
        private ?BaseRole $selectedRole = null,
        private Grant|RoleContribution|null $contribution = null,
        private ?array $matching = [],
        public bool $qualifiedSuperAdmin = false,
        public ?ReadAttempt $readAttempt = null,
        public array $sourceStates = [],
        public ?ResolvedAssignmentScope $assignmentScope = null,
        public ?AuthorityTransaction $authorityTransaction = null,
        public ?BatchInputs $batchInputs = null,
        public bool $dynamicRead = false,
        private bool $primaryRequested = false,
    ) {}

    public function withDynamicRead(): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $this->selectedRole, $this->contribution, $this->matching, $this->qualifiedSuperAdmin, $this->readAttempt, $this->sourceStates, $this->assignmentScope, $this->authorityTransaction, $this->batchInputs, true, $this->primaryRequested);
    }

    public function withAuthorityTransaction(?AuthorityTransaction $transaction): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $this->selectedRole, $this->contribution, $this->matching, $this->qualifiedSuperAdmin, $this->readAttempt, $this->sourceStates, $this->assignmentScope, $transaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    public function reads(): Reads
    {
        return $this->primaryRequested ? Reads::Primary : $this->selectedPanel->settings()->reads();
    }

    public function requiresPrimary(): bool
    {
        return $this->primaryRequested;
    }

    public function panel(): Panel
    {
        return $this->selectedPanel;
    }

    public function scope(): AccessScope
    {
        return $this->selectedScope;
    }

    /** @return list<AssignmentScopeRef> */
    public function scopes(): array
    {
        $contexts = [];
        foreach ($this->sourceScopes() as $scope) {
            $contexts[$scope->context->key()] = $scope->context;
        }

        return array_values($contexts);
    }

    /** @return list<AccessScope> */
    public function sourceScopes(): array
    {
        $scopes = $this->selectedScope->context->isGlobal() || $this->selectedPanel->scopeDeclaration()?->mode === AssignmentScopeMode::Isolated
            ? [$this->selectedScope]
            : [AccessScope::in($this->selectedScope->tenant), $this->selectedScope];

        if (! $this->selectedScope->tenant->isGlobal() && $this->selectedPanel->tenants()->globalRoles() !== []) {
            foreach ($scopes as $scope) {
                $scopes[] = AccessScope::in(tenant: TenantRef::global(), context: $scope->context);
            }
        }

        return $scopes;
    }

    /**
     * The input of the scope evaluator in the Access phase: the common runtime (no role, no contribution) or the one of
     * the contribution this frame qualifies.
     */
    public function scopeRuntime(SubjectRef $subject, bool $common = false): AssignmentScopeRuntime
    {
        return new AssignmentScopeRuntime(
            panel: $this->selectedPanel, scope: $this->selectedScope, subject: $subject, user: $this->subject,
            role: $common ? null : $this->selectedRole, grant: $common ? null : $this->contribution, actor: $this->selectedActor,
            actorModel: $this->actorSubject, now: $this->decisionNow, phase: AssignmentScopePhase::Access,
        );
    }

    public function acceptsContributionScope(AccessScope $scope): bool
    {
        return self::scopeIn($scope, $this->sourceScopes());
    }

    /** @param list<AccessScope> $accepted */
    public static function scopeIn(AccessScope $scope, array $accepted): bool
    {
        foreach ($accepted as $candidate) {
            if ($candidate->equals($scope)) {
                return true;
            }
        }

        return false;
    }

    public function withScope(AccessScope $scope): self
    {
        return new self($this->selectedPanel, $scope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $this->selectedRole, $this->contribution, $this->matching, $this->qualifiedSuperAdmin, $this->readAttempt, $this->sourceStates, $scope->equals($this->selectedScope) ? $this->assignmentScope : null, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    public function withAssignmentScope(ResolvedAssignmentScope $resolved): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $this->selectedRole, $this->contribution, $this->matching, $this->qualifiedSuperAdmin, $this->readAttempt, $this->sourceStates, $resolved, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    public function resource(): ?object
    {
        return $this->selectedResource;
    }

    public function state(): CodeStateToken|StateToken
    {
        return $this->token;
    }

    public function now(): DateTimeImmutable
    {
        return $this->decisionNow;
    }

    public function subjectModel(): ?Model
    {
        return $this->subject;
    }

    public function actor(): ActorRef
    {
        return $this->selectedActor;
    }

    public function actorModel(): ?Model
    {
        return $this->actorSubject;
    }

    public function role(): ?BaseRole
    {
        return $this->selectedRole;
    }

    public function grant(): Grant|RoleContribution|null
    {
        return $this->contribution;
    }

    /** @return list<Grant> */
    public function matchingGrants(): array
    {
        return $this->matching ?? throw new VisibilityNotSupportedException('row_dependent_matching_grants');
    }

    public function forContribution(Grant|RoleContribution $grant, ?BaseRole $role = null): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $role, $grant, $this->matching, $this->qualifiedSuperAdmin, $this->readAttempt, $this->sourceStates, $this->assignmentScope, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    public function withState(CodeStateToken|StateToken $state): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $state, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $this->selectedRole, $this->contribution, $this->matching, $this->qualifiedSuperAdmin, $this->readAttempt, $this->sourceStates, $this->assignmentScope, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    public function withReadAttempt(ReadAttempt $attempt): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $this->selectedRole, $this->contribution, $this->matching, $this->qualifiedSuperAdmin, $attempt, $this->sourceStates, $this->assignmentScope, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    /** @param array<string, StateToken> $states */
    public function withSourceStates(array $states, ?StateToken $database = null): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $database ?? $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, $this->selectedRole, $this->contribution, $this->matching, $this->qualifiedSuperAdmin, $this->readAttempt, $states, $this->assignmentScope, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    /** @param list<Grant> $grants */
    public function withAuthority(array $grants, bool $superAdmin): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, null, null, $grants, $superAdmin, $this->readAttempt, $this->sourceStates, $this->assignmentScope, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }

    /** The frame a query predicate sees: the matching grants differ per row, so reading them is unsupported rather than empty. */
    public function withRowAuthority(bool $superAdmin): self
    {
        return new self($this->selectedPanel, $this->selectedScope, $this->token, $this->decisionNow, $this->selectedActor, $this->subject, $this->actorSubject, $this->selectedResource, null, null, null, $superAdmin, $this->readAttempt, $this->sourceStates, $this->assignmentScope, $this->authorityTransaction, $this->batchInputs, $this->dynamicRead, $this->primaryRequested);
    }
}
