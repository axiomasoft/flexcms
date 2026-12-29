<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Sources;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Opt-in batched role-grant reader consumed by `decideMany()` across multiple subjects and scopes.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BatchesRoleGrants extends ProvidesRoleGrants
{
    /**
     * Fetches role assignments for multiple subjects across the given scopes in one batched read.
     *
     * Return a map keyed by subject reference key (`$subject->key()`); omitted subjects have no role grants.
     *
     * @param  list<SubjectRef>  $subjects
     * @param  list<AccessScope>  $scopes
     * @return array<string, iterable<RoleContribution>>
     */
    public function roleGrantsMany(array $subjects, array $scopes, EvaluationContext $context): array;
}
