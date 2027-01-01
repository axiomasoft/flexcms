<?php

declare(strict_types=1);

namespace Tests\Support\Topology;

use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Runtime\Tenancy\CellTenantBinding;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Flex\Tenancy\Runtime\Contracts\TenantBindingAuthority;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Context\ContextDenied;

/** Single-account host. Only this process's deployed binding may enter the receiver cell. */
final readonly class CellAccount implements AccountIsolationMapper, TenantBindingAuthority
{
    public function __construct(private CellTenantBinding $binding, private PhysicalBinding $physical) {}

    public function verify(PhysicalBinding $binding, TenantContext $context): VerifiedBinding
    {
        if ($binding !== $this->physical || $context->id() !== $this->binding->accountId) {
            throw new ScopeStale('Unexpected binding for the receiver.');
        }

        return new VerifiedBinding(
            new BindingExpectation($binding->bindingId, $binding->accountIncarnation, $this->binding->recoveryGeneration),
            'tenant-postgres',
            $this->binding->recoveryGeneration,
        );
    }

    public function selection(AccountRef $account, ?WorkspaceRef $workspace = null): Selection
    {
        if ($account->id !== $this->binding->accountId || $account->status !== 'active' || $workspace !== null) {
            throw new ContextDenied;
        }

        return $this->binding->toSelection();
    }

    public function context(ContextState $state): ?TenantContext
    {
        $context = $state->context;
        if ($context === null || $context->identity->namespace !== 'account'
            || $context->identity->id !== $this->binding->accountId
            || $context->binding->resourceRef !== $this->binding->resourceRef
            || $context->binding->incarnation !== $this->binding->incarnation
            || $context->binding->routeRevision !== $this->binding->recoveryGeneration) {
            return null;
        }

        return new TenantContext(new AccountRef($this->binding->accountId, 'receiver', 'active', [], []));
    }
}
