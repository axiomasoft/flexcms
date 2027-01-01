<?php

declare(strict_types=1);

namespace App\Composition\Tenancy;

use AzGuard\Contracts\Tenancy\HostTenantResolver;
use AzGuard\Exceptions\Changes\TenantMismatchException;
use AzGuard\Kernel\Identity\TenantRef;
use Flex\Access\Data\RecordContext;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Tenant\Enums\IsolationMode;

/** The verified host partition constrains implicit and explicit selections, including CLI grant changes. */
final readonly class BoundAccount implements HostTenantResolver
{
    public function __construct(
        private TenancyManager $tenancy,
        private ContextStateHolder $contexts,
        private PhysicalBinding $binding,
        private PhysicalBindingVerifier $verifier,
        private DatabaseManager $databases,
    ) {}

    public function current(): TenantRef
    {
        $tenant = $this->tenancy->context();
        $execution = $this->contexts->current();
        if (! $tenant instanceof TenantContext || $tenant->isBoxed() || ! in_array($tenant->account->status, ['active', 'trial'], true)
            || ! $execution instanceof ExecutionContext || $execution->isolationMode !== IsolationMode::Tenant
            || $execution->tenantId !== $tenant->id() || $this->binding->mode !== 'open'
            || $execution->restoreEpoch !== $this->binding->restoreEpoch) {
            throw new TenantMismatchException('The active account and its deployment must match the admitted execution context.');
        }

        // A runtime binding alone cannot prove that the selected connection still reaches that database.
        try {
            $this->verifier->verify($this->binding, $tenant, $this->databases->connection());
        } catch (ScopeStale $error) {
            throw new TenantMismatchException('The connection does not belong to the active account.', previous: $error);
        }

        return RecordContext::tenant($tenant->id());
    }

    public function resolve(Request $request): TenantRef
    {
        return $this->current();
    }
}
