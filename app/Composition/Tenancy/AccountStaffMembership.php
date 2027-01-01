<?php

declare(strict_types=1);

namespace App\Composition\Tenancy;

use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use Flex\Access\Data\RecordContext;
use Flex\Access\Enums\PrincipalKind;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\Models\StaffUser;
use Tenant\Enums\IsolationMode;

/** The membership projection owns the active flag on the staff row of the verified account database. */
final readonly class AccountStaffMembership implements TenantMembership
{
    public function __construct(private ContextStateHolder $contexts) {}

    public function isMember(SubjectRef $subject, TenantRef $tenant): bool
    {
        $execution = $this->contexts->current();
        if (! $execution instanceof ExecutionContext || $execution->isolationMode !== IsolationMode::Tenant
            || ! $tenant->equals(RecordContext::tenant($execution->tenantId))
            || $subject->type() !== PrincipalKind::Staff->subjectType()) {
            return false;
        }

        return StaffUser::query()
            ->whereKey($subject->id())
            ->where('installation_id', $execution->installationId)
            ->where('is_active', true)
            ->toBase()
            ->whereNull('revoked_at')
            ->exists();
    }
}
