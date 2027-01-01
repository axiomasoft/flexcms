<?php

declare(strict_types=1);

namespace Flex\Access\Access\Internal;

use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\TenantRef;
use Flex\Access\Data\AccessSubject;
use Flex\Access\Data\RecordContext;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\RevocablePrincipal;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Tenant\Enums\IsolationMode;

/** @internal Both record decisions and query visibility go through the same subject and tenant checks. */
#[Internal]
final readonly class FlexAccessContextMapper
{
    public function __construct(
        private ?TenancyManager $tenancy = null,
        private ?ContextStateHolder $contextHolder = null,
    ) {}

    public function subject(Principal $principal): ?AccessSubject
    {
        if ($principal instanceof AgentPrincipalIdentity) {
            $principal = $principal->principal;
        }

        if ($principal instanceof AccessPrincipal) {
            if (! $principal->kind->isAuthenticated()) {
                return null;
            }
            if ($principal->tenantId !== null) {
                $active = $this->contextHolder?->current();
                $tenantId = $active instanceof ExecutionContext ? $active->tenantId : $this->tenancy?->context()?->id();
                if ($tenantId !== $principal->tenantId) {
                    return null;
                }
            }

            $owner = $principal->delegatingUserId !== null
                ? PrincipalKind::Staff->subject($principal->delegatingUserId)
                : $principal->kind->subject($principal->id);

            return new AccessSubject($owner, $principal);
        }

        if (! $principal instanceof AzGuardSubject || ($principal instanceof RevocablePrincipal && ! $principal->mayAct())) {
            return null;
        }

        // A generic invocation type such as "user" cannot identify an authorization subject.
        $subject = $principal->azguardRef();
        if ($subject->id() !== $principal->principalId() || ($principal instanceof Model && $subject->type() !== $principal->getMorphClass())) {
            return null;
        }

        return new AccessSubject($subject);
    }

    public function scope(?RecordContext $context = null): ?AccessScope
    {
        $exec = $this->contextHolder?->current();
        if ($exec instanceof ExecutionContext) {
            $tenant = match ($exec->isolationMode) {
                IsolationMode::Single => TenantRef::global(),
                IsolationMode::Tenant => RecordContext::tenant($exec->tenantId),
                IsolationMode::Central => null,
            };
            $active = RecordContext::fromDimension($exec->scope);
        } else {
            $current = $this->tenancy?->context();
            if (! $current instanceof TenantContext) {
                return null;
            }
            $tenant = $current->isBoxed() ? TenantRef::global() : RecordContext::tenant($current->id());
            $active = $current->workspace instanceof WorkspaceRef
                ? new RecordContext($current->workspace->type, $current->workspace->id)
                : null;
        }

        // Record metadata may narrow an unscoped query. It may never change an admitted site.
        if (! $tenant instanceof TenantRef || ($context instanceof RecordContext && $active instanceof RecordContext && ! $context->assignment->equals($active->assignment))) {
            return null;
        }

        return AccessScope::in($tenant, ($active ?? $context)?->assignment);
    }
}
