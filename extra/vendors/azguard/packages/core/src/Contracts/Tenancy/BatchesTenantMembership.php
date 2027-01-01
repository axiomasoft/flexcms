<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Tenancy;

use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Opt-in batched tenant membership check used when scanning directory candidates.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BatchesTenantMembership extends TenantMembership
{
    /**
     * Tells which of the given subjects belong to the tenant in one batched check.
     *
     * Return a map keyed by subject reference key (`$subject->key()`); omitted subjects are denied.
     *
     * @param  list<SubjectRef>  $subjects
     * @return array<string, bool>
     */
    public function members(array $subjects, TenantRef $tenant): array;
}
