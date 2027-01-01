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
use Flex\Access\Enums\PrincipalKind;
use Flex\Identity\Models\StaffUser;
use Flex\Site\Models\Site;

final readonly class SiteMembership implements AssignmentScopeMembership, FiltersAccessQueries
{
    public function isMember(SubjectRef $subject, AssignmentScopeRef $context): bool
    {
        if ($subject->type() !== PrincipalKind::Staff->subjectType() || $context->isGlobal() || $context->type() !== SiteAssignmentScope::TYPE) {
            return false;
        }

        // Evaluate both active flags and installation ownership in one database snapshot.
        $staff = new StaffUser;
        $site = new Site;

        return $staff->newQuery()->getQuery()
            ->join($site->getTable(), $staff->qualifyColumn('installation_id'), '=', $site->qualifyColumn('installation_id'))
            ->where($staff->qualifyColumn('id'), $subject->id())
            ->where($staff->qualifyColumn('is_active'), true)
            ->whereNull($staff->qualifyColumn('revoked_at'))
            ->where($site->qualifyColumn('site_id'), $context->id())
            ->where($site->qualifyColumn('is_active'), true)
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
