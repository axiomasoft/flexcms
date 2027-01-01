<?php

declare(strict_types=1);

namespace AzGuard\Scopes\Contracts;

use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Opt-in batched assignment-scope membership check used when scanning directory candidates.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BatchesAssignmentScopeMembership extends AssignmentScopeMembership
{
    /**
     * Tells which of the given assignment scopes the subject belongs to in one batched check.
     *
     * Return a map keyed by assignment-scope reference key (`$context->key()`); omitted scopes are denied.
     *
     * @param  list<AssignmentScopeRef>  $contexts
     * @return array<string, bool>
     */
    public function members(SubjectRef $subject, array $contexts): array;
}
