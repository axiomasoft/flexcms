<?php

declare(strict_types=1);

namespace Flex\Site\Scopes;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Scopes\Contracts\AssignmentScopeMembership;
use Flex\Identity\Models\StaffUser;
use Flex\Site\Models\Site;

final readonly class SiteMembership implements AssignmentScopeMembership, FiltersAccessQueries
{
    public function isMember(SubjectRef $subject, AssignmentScopeRef $context): bool
    {
        if ($subject->type() !== 'staff_user' || $context->isGlobal() || $context->type() !== 'site') {
            return false;
        }

        $user = (new StaffUser)->newQuery()->getQuery()
            ->where('id', $subject->id())
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->first();

        if (! is_object($user) || ! is_string($user->installation_id ?? null)) {
            return false;
        }

        return (new Site)->newQuery()->getQuery()
            ->where('installation_id', $user->installation_id)
            ->where('site_id', $context->id())
            ->where('is_active', true)
            ->exists();
    }

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        if ($context->scope()->context->isGlobal()) {
            return AccessPredicate::pass();
        }

        return $this->isMember($request->subject(), $context->scope()->context)
            ? AccessPredicate::pass()
            : AccessPredicate::deny();
    }
}
