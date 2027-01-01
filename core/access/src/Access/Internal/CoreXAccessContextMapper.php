<?php

declare(strict_types=1);

namespace Flex\Access\Access\Internal;

use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use Flex\Access\Data\RecordContext;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\GuestPrincipal;
use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\ExecutionContext;
use Packman\Attributes\Internal;
use Tenant\Enums\IsolationMode;

/** @internal Maps trusted CoreX identity and ExecutionContext into AzGuard references. */
#[Internal]
final readonly class CoreXAccessContextMapper
{
    public function __construct(
        private ?TenancyManager $tenancy = null,
        private ?ContextStateHolder $contextHolder = null,
    ) {}

    public function subject(Principal $principal): SubjectRef
    {
        if ($principal instanceof AgentPrincipalIdentity) {
            $principal = $principal->principal;
        }

        if ($principal instanceof AccessPrincipal) {
            if ($principal->kind === PrincipalKind::AiAgent && $principal->delegatingUserId !== null && $principal->delegatingUserId !== '') {
                return SubjectRef::of(PrincipalKind::Staff->subjectType(), $principal->delegatingUserId);
            }

            return SubjectRef::of($principal->kind->subjectType(), $principal->id);
        }

        if ($principal instanceof AzGuardSubject) {
            return $principal->azguardRef();
        }

        if ($principal instanceof GuestPrincipal) {
            return SubjectRef::of($principal->kind()->value, $principal->principalId());
        }

        return SubjectRef::of($principal->principalType()->value, $principal->principalId());
    }

    public function scope(?RecordContext $context = null): ?AccessScope
    {
        $exec = $this->contextHolder?->current();
        if ($exec instanceof ExecutionContext) {
            // Without tenant isolation grants are stored under the global tenant, as in the boxed branch below.
            $tenant = $exec->isolationMode === IsolationMode::Single
                ? TenantRef::global()
                : TenantRef::of('tenant', $exec->tenantId);
            $assignment = $context instanceof RecordContext
                ? AssignmentScopeRef::of($context->type, $context->id)
                : AssignmentScopeRef::of($exec->scope->scopeType, $exec->scope->scopeId);

            return AccessScope::in($tenant, $assignment);
        }

        $current = $this->tenancy?->context();
        if (! $current instanceof TenantContext) {
            return null;
        }

        $tenant = $current->isBoxed() ? TenantRef::global() : TenantRef::of('account', $current->account->id);
        $assignment = match (true) {
            $context instanceof RecordContext => AssignmentScopeRef::of($context->type, $context->id),
            $current->workspace instanceof WorkspaceRef => AssignmentScopeRef::of('workspace', $current->workspace->id),
            default => AssignmentScopeRef::global(),
        };

        return AccessScope::in($tenant, $assignment);
    }

    public function tenantRef(): ?TenantRef
    {
        return $this->scope()?->tenant;
    }

    public function assignmentScopeRef(?RecordContext $context = null): ?AssignmentScopeRef
    {
        return $this->scope($context)?->context;
    }
}
