<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\Panel;
use AzGuard\Tenancy\TenantMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Packman\Attributes\Internal;
use Throwable;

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
        $ref = $this->reference($panel, $subject);
        $admission = $ref === null ? null : $this->authorizer->admission($panel, $ref, model: $subject);

        if ($ref === null || $admission === null) {
            return null;
        }
        // The model of the reference: with a subject resolver it may be another record than the authenticated user.
        [$scope, $model] = $admission;

        if (($scope->tenant->isGlobal() && $panel->tenants()->mode() === TenantMode::Required) || ! $this->authorizer->hasQualifyingRole($panel, $ref, $scope, $model, modelResolved: true)) {
            return null;
        }
        $entry = $panel->entry();

        if ($entry === null) {
            return $scope;
        }
        [, $permission] = $this->authorizer->resolve($panel->subjectResolver() === null ? $subject : $ref, $entry, $panel->id());
        $request = AccessRequest::for($ref, $permission)->inScope($scope);
        $resolvedModel = $panel->subjectResolver() === null ? ($model ?? $subject) : $model;

        if ($resolvedModel !== null) {
            $request = $request->withSubjectModel($resolvedModel);
        }

        return $this->authorizer->decide($panel, $request)->allowed() ? $scope : null;
    }

    /**
     * The identity every check inside the panel uses for this user, or null when the panel does not accept it. A subject
     * resolver decides the identity alone, so the roles of the raw model never open a panel that maps it to another subject.
     */
    private function reference(Panel $panel, Model $subject): ?SubjectRef
    {
        if ($panel->subjectResolver() !== null) {
            try {
                $ref = $panel->sourceContainer()->make(ModelSubjectResolver::class)->resolveSubject($panel, $subject);
            } catch (Throwable $error) {
                Log::warning('AzGuard panel admission could not resolve the subject.', ['panel' => $panel->id(), 'exception' => $error::class]);

                return null;
            }

            return $panel->accepts($ref) ? $ref : null;
        }
        $key = $subject->getKey();

        return $panel->accepts($subject) && (is_int($key) || is_string($key)) ? SubjectRef::of($subject->getMorphClass(), $key) : null;
    }
}
