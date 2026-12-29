<?php

declare(strict_types=1);

namespace CoreX\Access\Access\Internal;

use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use CoreX\Access\Data\RecordContext;
use CoreX\Access\GuestPrincipal;
use CoreX\Access\Principal as AccessPrincipal;
use CoreX\Context\ContextStateHolder;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\Contracts\TenancyManager;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Context\ExecutionContext;
use Packman\Attributes\Internal;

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
        if ($principal instanceof AccessPrincipal) {
            return SubjectRef::of($principal->kind->value, $principal->id);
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
            $tenant = TenantRef::of('tenant', $exec->tenantId);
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
