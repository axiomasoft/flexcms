<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\Panel;
use AzGuard\Tenancy\TenantMode;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * Entry into the interface of a panel: one evaluator for routes and admin panels.
 *
 * The subject is admitted when the panel accepts it, it is a member of the tenant and assignment scope of the request,
 * and it holds at least one qualifying role of the panel there, from any source. While no assignment scope is selected,
 * one whole qualifying role contribution in an eligible assignment scope of the tenant is enough, so a role bound to a
 * project lets the subject open the interface and choose that project. Then the entry permission of the panel, when it
 * has one, is decided in the scope of the request as any other check (AND).
 *
 * Admission is not a decision on an action: direct grants and policy-only allows never admit, and admission grants
 * nothing; actions and visibility are still checked in their exact scope. A source that fails or cannot select the
 * assignment scopes of its role assignments refuses entry.
 *
 * @internal
 */
#[Internal]
final readonly class PanelAdmission
{
    public function __construct(private Authorizer $authorizer) {}

    /**
     * The scope of the request the subject enters, or null when the subject is not admitted.
     */
    public function admit(Panel $panel, Model $subject): ?AccessScope
    {
        if (! $panel->accepts($subject)) {
            return null;
        }
        $key = $subject->getKey();

        if (! is_int($key) && ! is_string($key)) {
            return null;
        }
        $ref = SubjectRef::of($subject->getMorphClass(), $key);
        $scope = $this->authorizer->admissionScope($panel, $ref, model: $subject);

        if ($scope === null || ($scope->tenant->isGlobal() && $panel->tenants()->mode() === TenantMode::Required) || ! $this->authorizer->hasQualifyingRole($panel, $ref, $scope, $subject, modelResolved: true)) {
            return null;
        }
        $entry = $panel->entry();

        if ($entry === null) {
            return $scope;
        }
        [, $permission] = $this->authorizer->resolve($subject, $entry, $panel->id());

        return $this->authorizer->decide($panel, AccessRequest::for($ref, $permission)->withSubjectModel($subject)->inScope($scope))->allowed() ? $scope : null;
    }
}
