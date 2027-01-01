<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Authorization\Internal\Pipeline\Stages\AuthorityStage;
use AzGuard\Authorization\Internal\Pipeline\Stages\PrepareStage;
use AzGuard\Authorization\Internal\Pipeline\Trace;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Catalog\Internal\RoleCompiler;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\PatternMatcher;
use AzGuard\Kernel\Permissions\PermissionSet;
use AzGuard\Panels\Panel;
use AzGuard\Tenancy\Internal\TenantMembershipRestriction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;
use Throwable;

/**
 * @internal Evaluates subject-level qualification queries: super-admin status, held roles, assignable permission sets,
 * admission scopes, and role presence across assignment scopes.
 *
 * @phpstan-import-type CompiledRole from RoleCompiler
 */
#[Internal]
final readonly class SubjectQualifier
{
    public function __construct(
        private PrepareStage $prepare,
        private AuthorityStage $authority,
        private BatchEvaluation $batch,
        private TenantMembershipRestriction $membership,
        private RecursionGuard $recursion,
    ) {}

    public function isSuperAdmin(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false): bool
    {
        $key = $this->recursion->scopeKey($panel, $subject, 'superadmin.qualify', $scope);

        return $this->recursion->guard(
            $key,
            'Recursive super-admin qualification of the same panel, subject and scope.',
            function () use ($panel, $subject, $scope, $model, $primaryRequested): bool {
                $now = Carbon::now('UTC')->toDateTimeImmutable();
                $trace = new Trace(false);
                [$request, $catalog, $frame, $denial] = $this->prepare->prepareSuperAdmin($panel, $subject, $scope, $trace, $now, $model, $primaryRequested);

                if ($denial !== null) {
                    return false;
                }

                try {
                    [$frame, , $denial] = $this->authority->qualify($request, $frame, $catalog, $trace, matchPermissionFirst: false);
                    $frame = $frame->readAttempt?->confirm($frame) ?? $frame;

                    return $denial === null && $frame->qualifiedSuperAdmin;
                } catch (Throwable $error) {
                    $trace->error('state', $error instanceof ConsistencyException ? 'consistency_error' : 'source_error', 'sources', $error);

                    return false;
                }
            },
        );
    }

    /**
     * The roles the subject holds in the scope: the role contributions that qualify there, the same way as for
     * `isSuperAdmin()`, each once in the order of the sources. Not a decision: `decide()` stays the answer to a check.
     *
     * @return list<RoleKey>
     */
    public function roles(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false, bool $modelResolved = false): array
    {
        $roles = [];
        foreach ($this->qualified($panel, $subject, $scope, $model, $primaryRequested, $modelResolved)[0] as [$item]) {
            if ($item instanceof RoleContribution) {
                $roles[$item->role->full()] ??= $item->role;
            }
        }

        return array_values($roles);
    }

    /**
     * The Grants permissions of the catalog of the tenant that the qualified contributions in the scope assign:
     * roles expanded by their code definitions, direct grants and grants to all; a super-admin role assigns every
     * Grants permission. PolicyOnly permissions are never in the set. Names are in byte order; the set is valid until
     * the earliest expiry of a contribution that adds to it. Not a decision: restrictions, policies and membership are applied by `decide()`.
     */
    public function permissionSet(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false): PermissionSet
    {
        [$qualified, $catalog] = $this->qualified($panel, $subject, $scope, $model, $primaryRequested);
        $grants = [];
        foreach ($catalog->all() as $local => $definition) {
            if ($definition->authority === PermissionAuthority::Grants) {
                $grants[] = $local;
            }
        }
        $assignable = array_fill_keys($grants, true);
        $held = [];
        $until = null;
        foreach ($qualified as [$item, $role]) {
            $everything = $item instanceof RoleContribution && $role !== null && $role['super_admin'];
            $patterns = $item instanceof Grant ? [$item->pattern->local()] : ($role['permissions'] ?? []);
            $covered = $everything ? $grants : [];
            // An exact pattern covers only itself: a lookup. Only wildcards are matched against the catalog. Patterns
            // come from grant values and compiled roles and catalog keys from definitions, all validated already.
            foreach ($everything ? [] : $patterns as $pattern) {
                if (! str_ends_with($pattern, '*')) {
                    if (isset($assignable[$pattern])) {
                        $covered[] = $pattern;
                    }

                    continue;
                }
                foreach ($grants as $local) {
                    if (PatternMatcher::coversValidated($pattern, $local)) {
                        $covered[] = $local;
                    }
                }
            }
            $adds = $covered !== [];
            foreach ($covered as $local) {
                $held[$local] = true;
            }

            if ($adds && $item->expiresAt !== null && ($until === null || $item->expiresAt < $until)) {
                $until = $item->expiresAt;
            }
        }

        $held = array_keys($held);
        sort($held, SORT_STRING);

        return PermissionSet::of(array_map(static fn (string $local): PermissionPattern => PermissionPattern::of($panel->id(), $local), $held), $until);
    }

    /**
     * The scope a request of the subject takes in the panel together with the resolved subject model: the
     * given scope or tenant, otherwise the ambient scope of the panel and its tenant and assignment scope resolvers,
     * as for a decision. Null when the scope boundary refuses it, the subject is not a member of its tenant, or an
     * input fails. Scope membership is a restriction of the decisions inside the scope.
     *
     * @return array{AccessScope, ?Model}|null
     */
    public function admission(Panel $panel, SubjectRef $subject, AccessScope|TenantRef|null $scope = null, ?Model $model = null): ?array
    {
        $request = AccessRequest::for($subject, PermissionKey::of($panel->id(), 'superadmin.qualify'));
        $request = match (true) {
            $scope instanceof AccessScope => $request->inScope($scope),
            $scope instanceof TenantRef => $request->inTenant($scope),
            default => $request,
        };

        if ($model !== null) {
            $request = $request->withSubjectModel($model);
        }

        try {
            [, , $frame, $denial] = $this->prepare->inputs($panel, $request, null, new Trace(false), qualificationOnly: true);

            if ($denial !== null || $this->membership->check($request, $frame)->denied()) {
                return null;
            }

            return [$frame->scope(), $frame->subjectModel()];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The scope a request of the subject takes in the panel: the given one, otherwise the ambient scope of
     * the panel and its tenant and assignment scope resolvers, as for a decision.
     */
    public function admissionScope(Panel $panel, SubjectRef $subject, AccessScope|TenantRef|null $scope = null, ?Model $model = null): ?AccessScope
    {
        return $this->admission($panel, $subject, $scope, $model)[0] ?? null;
    }

    /**
     * Whether the subject holds at least one qualifying role in the admitted scope, or (only when the
     * admitted context is global) in at least one eligible assignment scope of the tenant. Caller must already have
     * verified tenant membership for `$scope->tenant` via `admission()` / `admissionScope()`.
     */
    public function hasQualifyingRole(
        Panel $panel,
        SubjectRef $subject,
        AccessScope $scope,
        ?Model $model = null,
        bool $modelResolved = false,
        bool $primaryRequested = false,
    ): bool {
        if ($this->roles($panel, $subject, $scope, $model, $primaryRequested, $modelResolved) !== []) {
            return true;
        }

        if (! $scope->context->isGlobal() || ($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) === AssignmentScopeMode::None) {
            return false;
        }

        /** @var array<string, AssignmentScopeRef> $candidates */
        $candidates = [];

        foreach (array_keys($panel->scopeDefinitions()) as $type) {
            foreach ($this->roleScopes($panel, $subject, $scope->tenant, $type, $model, $modelResolved) ?? [] as $context) {
                $candidates[$context->key()] = $context;
            }
        }

        if ($candidates === []) {
            return false;
        }

        return $this->hasRoleInScopes($panel, $subject, $scope->tenant, array_values($candidates), $model, $modelResolved, $primaryRequested);
    }

    /**
     * Assignment scopes of one type of the tenant in which a source holds a role assignment of the subject.
     * A prefilter of raw witnesses, never an answer: each scope is qualified again on its own. Null when a source
     * cannot select assignment scopes or fails.
     *
     * @return list<AssignmentScopeRef>|null
     */
    public function roleScopes(Panel $panel, SubjectRef $subject, TenantRef $tenant, string $type, ?Model $model = null, bool $modelResolved = false): ?array
    {
        $now = Carbon::now('UTC')->toDateTimeImmutable();

        try {
            [$request, , $frame, $denial] = $this->prepare->prepareSuperAdmin($panel, $subject, AccessScope::in($tenant), new Trace(false), $now, $model, subjectResolved: $modelResolved);

            if ($denial !== null || $frame->readAttempt === null) {
                return null;
            }
            $scopes = [];
            foreach ($frame->readAttempt->selections($request, $frame, $type) as [, $item]) {
                if ($item instanceof RoleContribution && ! $item->scope->context->isGlobal()) {
                    $scopes[$item->scope->context->key()] = $item->scope->context;
                }
            }
            $frame->readAttempt->confirm($frame);

            return array_values($scopes);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Qualified contributions of the subject in the scope through the super-admin preparation and qualification; a
     * refusal of the scope, a source error or a changing read leaves none, as `isSuperAdmin()` answers false.
     *
     * @return array{list<array{Grant|RoleContribution, CompiledRole|null}>, PanelCatalog}
     */
    private function qualified(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false, bool $modelResolved = false): array
    {
        $key = $this->recursion->scopeKey($panel, $subject, 'contributions.qualify', $scope);

        return $this->recursion->guard(
            $key,
            'Recursive qualification of the same panel, subject and scope.',
            function () use ($panel, $subject, $scope, $model, $primaryRequested, $modelResolved): array {
                $now = Carbon::now('UTC')->toDateTimeImmutable();
                $trace = new Trace(false);
                [$request, $catalog, $frame, $denial] = $this->prepare->prepareSuperAdmin($panel, $subject, $scope, $trace, $now, $model, $primaryRequested, $modelResolved);

                if ($denial !== null) {
                    return [[], $catalog];
                }

                try {
                    if ($catalog->isDynamic() && $frame->readAttempt !== null) {
                        $catalog = $frame->readAttempt->catalog();
                        $frame = $frame->withDynamicRead();
                    }
                    [$frame, $qualified, $denial] = $this->authority->qualifiedContributions($request, $frame, $catalog, $trace);
                    $frame->readAttempt?->confirm($frame);

                    return [$denial === null ? $qualified : [], $catalog];
                } catch (Throwable $error) {
                    $trace->error('state', $error instanceof ConsistencyException ? 'consistency_error' : 'source_error', 'sources', $error);

                    return [[], $catalog];
                }
            },
        );
    }

    /**
     * @param  non-empty-list<AssignmentScopeRef>  $contexts
     */
    private function hasRoleInScopes(
        Panel $panel,
        SubjectRef $subject,
        TenantRef $tenant,
        array $contexts,
        ?Model $model,
        bool $modelResolved,
        bool $primaryRequested,
    ): bool {
        $batch = new BatchInputs;

        try {
            $now = Carbon::now('UTC')->toDateTimeImmutable();

            if ($modelResolved) {
                $batch->seedSubject($panel, $subject, $model);
            }

            /** @var list<array{Panel, AccessRequest}> $requests */
            $requests = [];

            foreach ($contexts as $context) {
                $request = AccessRequest::for($subject, PermissionKey::of($panel->id(), 'superadmin.qualify'))
                    ->inScope(AccessScope::in($tenant, $context));

                if ($model !== null) {
                    $request = $request->withSubjectModel($model);
                }

                if ($primaryRequested) {
                    $request = $request->onPrimary();
                }

                $requests[] = [$panel, $request];
            }

            $eligible = $this->batch->prepareQualification($batch, $requests, $now, loadSubjects: ! $modelResolved);

            foreach ($eligible as ['request' => $request, 'catalog' => $catalog, 'frame' => $frame, 'trace' => $trace]) {
                $key = $this->recursion->scopeKey($panel, $subject, 'contributions.qualify', $frame->scope());

                $found = $this->recursion->guard(
                    $key,
                    'Recursive qualification of the same panel, subject and scope.',
                    function () use ($request, $catalog, $frame, $trace): bool {
                        try {
                            if ($catalog->isDynamic() && $frame->readAttempt !== null) {
                                $catalog = $frame->readAttempt->catalog();
                                $frame = $frame->withDynamicRead();
                            }
                            [$frame, $qualified, $denial] = $this->authority->qualifiedContributions($request, $frame, $catalog, $trace);
                            $frame->readAttempt?->confirm($frame);

                            if ($denial === null) {
                                foreach ($qualified as [$item]) {
                                    if ($item instanceof RoleContribution) {
                                        return true;
                                    }
                                }
                            }
                        } catch (Throwable $error) {
                            $trace->error('state', $error instanceof ConsistencyException ? 'consistency_error' : 'source_error', 'sources', $error);
                        }

                        return false;
                    },
                );

                if ($found) {
                    return true;
                }
            }

            return false;
        } finally {
            $batch->close();
        }
    }
}
