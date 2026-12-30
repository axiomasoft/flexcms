<?php

declare(strict_types=1);

namespace FlexCMS\Site\Scopes;

use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Scopes\Contracts\AssignmentScopeMembership;
use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Site\Models\Site;

final readonly class SiteMembership implements AssignmentScopeMembership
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
}
