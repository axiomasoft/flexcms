<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal\Pipeline\Stages;

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Authorization\Internal\ContributionQualifier;
use AzGuard\Authorization\Internal\EvaluationFrame;
use AzGuard\Authorization\Internal\Pipeline\Trace;
use AzGuard\Authorization\Internal\ReadAttempt;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Catalog\Internal\RoleCompiler;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Context\Internal\ContextIdentity;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Contracts\Scopes\AssignmentScopeEvaluator;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Internal\PatternMatcher;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Policies\Internal\PolicyDecider;
use AzGuard\Roles\BaseRole;
use AzGuard\Tenancy\Internal\TenantMembershipRestriction;
use Closure;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use RuntimeException;
use Throwable;

/**
 * @phpstan-import-type CompiledRole from RoleCompiler
 * @phpstan-import-type RoleLookup from PanelCatalog
 * @phpstan-import-type CompiledContributionIndex from PermissionSetCache
 */
#[Internal]
final readonly class AuthorityStage
{
    public function __construct(private Container $container, private PanelRegistry $registry, private PolicyDecider $policies, private TenantMembershipRestriction $membership) {}

    /** @return array{EvaluationFrame,Decision} */
    public function decide(AccessRequest $request, EvaluationFrame $frame, PanelCatalog $catalog, PermissionDefinition $definition, Trace $trace): array
    {
        $qualified = false;

        if ($definition->authority === PermissionAuthority::Grants) {
            [$frame, $qualified, $denial] = $this->qualify($request, $frame, $catalog, $trace);

            if ($denial !== null) {
                return [$frame, $denial];
            }

            if (! $qualified) {
                $trace->record('policy', 'skipped');

                return [$frame, Decision::deny(DecisionReason::NotGranted, $frame->state(), $frame->scope())];
            }
        } else {
            $trace->record('sources', 'skipped');
            $trace->record('superadmin', 'skipped');
        }

        try {
            $denied = $this->membership->check($request, $frame)->denied();
            $trace->record('membership', $denied ? 'restricted' : 'pass', 'membership', null, [], $denied ? 'deny' : 'pass');

            if ($denied) {
                return [$frame, Decision::deny(reason: DecisionReason::Restricted, state: $frame->state(), scope: $frame->scope(), component: 'membership')];
            }
        } catch (Throwable $error) {
            $trace->error('membership', 'restriction_error', 'membership', $error);

            return [$frame, Decision::deny(reason: DecisionReason::RestrictionError, state: $frame->state(), scope: $frame->scope(), component: 'membership')];
        }

        try {
            $veto = $this->policies->decide($request, $frame, $catalog, $definition->authority, qualified: $qualified);
            $binding = $catalog->policyBindings()[$request->permission()->local()] ?? null;
            $trace->record('policy', $binding === null ? 'skipped' : ($veto?->allowed() === false ? 'deny' : 'pass'),
                $binding === null ? null : ($binding->policy ?? $binding->ability), null,
                ['message' => $veto?->message, 'status' => $veto?->status, 'code' => $veto?->code],
                $binding === null ? 'skipped' : ($veto?->allowed() === false ? 'deny' : 'pass'));

            if ($veto !== null) {
                return [$frame, $veto];
            }
        } catch (Throwable $error) {
            $binding = $catalog->policyBindings()[$request->permission()->local()] ?? null;
            $component = $binding->policy ?? $binding->ability ?? 'policy';
            $trace->error('policy', 'policy_error', $component, $error);

            return [$frame, Decision::deny(DecisionReason::PolicyError, $frame->state(), $frame->scope(), $component)];
        }

        $reason = $definition->authority === PermissionAuthority::Policy ? DecisionReason::Policy : ($frame->qualifiedSuperAdmin ? DecisionReason::SuperAdmin : DecisionReason::Granted);

        return [$frame, Decision::allow($reason, $frame->state(), $frame->scope(), grants: $request->isTraced() ? $frame->matchingGrants() : [])];
    }

    /** @return array{EvaluationFrame,bool,?Decision} */
    public function qualify(AccessRequest $request, EvaluationFrame $frame, PanelCatalog $catalog, Trace $trace, bool $matchPermissionFirst = true): array
    {
        $permission = $request->permission()->local();

        if (! $trace->enabled && $frame->scope()->context->isGlobal() && $frame->panel()->grantConditions() === [] && $frame->readAttempt !== null) {
            return $this->qualifyIndexed($request, $frame, $catalog, $permission, $trace);
        }

        $matching = [];
        $superAdmin = false;
        $qualified = false;
        $roleIndex = $catalog->roleIndex();
        $roleCovers = [];
        [$frame, $denial, $count] = $this->walk(
            $request,
            $frame,
            $catalog,
            $trace,
            function (Source $source, Grant|RoleContribution $item, ?array $roleDefinition) use ($permission, $trace, $roleIndex, &$matching, &$superAdmin, &$qualified, &$roleCovers): void {
                $admin = $item instanceof RoleContribution && $this->superAdmin($roleDefinition);
                // Exact patterns are a lookup, as in permissionSet(); only wildcards are matched.
                $covers = self::covers($permission, $item, $roleDefinition, $roleIndex, $roleCovers);

                if (! $admin && ! $covers) {
                    $trace->record('contribution', 'not_matching', $source::class, null, [], 'skipped');

                    return;
                }

                $qualified = true;
                $superAdmin = $superAdmin || $admin;

                if ($item instanceof Grant && $covers) {
                    $matching[] = $item;
                }
                $trace->record('contribution', 'qualified', $source::class);

                if ($admin && $roleDefinition !== null && $roleDefinition['permissions'] === []) {
                    $trace->record('contribution', 'qualified_empty_super_admin', $source::class);
                }
            },
            function (Source $source, Grant|RoleContribution $item, ?array $roleDefinition) use ($matchPermissionFirst, $permission, $trace, $roleIndex, &$roleCovers): bool {
                if (! $matchPermissionFirst) {
                    return true;
                }

                $admin = $item instanceof RoleContribution && $this->superAdmin($roleDefinition);
                $covers = self::covers($permission, $item, $roleDefinition, $roleIndex, $roleCovers);

                if (! $admin && ! $covers) {
                    $trace->record('contribution', 'not_matching', $source::class, null, [], 'skipped');

                    return false;
                }

                return true;
            },
        );

        if ($denial !== null) {
            return [$frame, false, $denial];
        }
        $frame = $frame->withAuthority($matching, $superAdmin);
        $trace->record('sources', 'evaluated', null, null, ['count' => $count]);
        $trace->record('superadmin', $superAdmin ? 'qualified' : 'not_granted');

        return [$frame, $qualified, null];
    }

    /**
     * Fast path for global-scope, condition-free, non-traced evaluations: reuses or builds a request-scoped
     * compiled contribution index for O(1) exact lookups while preserving exact matching grants.
     *
     * @return array{EvaluationFrame,bool,?Decision}
     */
    private function qualifyIndexed(AccessRequest $request, EvaluationFrame $frame, PanelCatalog $catalog, string $permission, Trace $trace): array
    {
        $readAttempt = $frame->readAttempt;

        if ($readAttempt === null) {
            return [$frame, false, Decision::failed(DecisionReason::SourceError, $frame->state(), $frame->scope(), 'sources')];
        }

        $component = 'sources';

        try {
            try {
                $compiled = $readAttempt->compiledIndex($request, $frame);
            } catch (Throwable $error) {
                $component = $readAttempt->currentSource() ?? 'sources';

                throw $error;
            }

            if ($compiled === null) {
                try {
                    $contributions = $readAttempt->contributions($request, $frame, $trace);
                } catch (Throwable $error) {
                    $component = $readAttempt->currentSource() ?? 'sources';

                    throw $error;
                }

                $frame = $readAttempt->consumedFrame($frame);
                $memo = $this->container->make(PermissionSetCache::class);
                [$compiled, $cacheable] = self::compileIndex($contributions, $catalog, $frame, $memo);
                $readAttempt->rememberCompiledIndex($frame, $compiled, $cacheable);
            } else {
                $frame = $readAttempt->consumedFrame($frame);
            }
        } catch (Throwable $error) {
            $reason = $error instanceof ConsistencyException ? DecisionReason::ConsistencyError : DecisionReason::SourceError;
            $trace->error('sources', $reason->value, $component, $error);

            return [$frame, false, Decision::failed($reason, $frame->state(), $frame->scope(), $component)];
        }

        [$matching, $superAdmin, $qualified] = self::matchIndex($compiled, $permission);

        return [$frame->withAuthority($matching, $superAdmin), $qualified, null];
    }

    /**
     * @param  list<array{Source, Grant|RoleContribution}>  $contributions
     * @return array{CompiledContributionIndex, bool}
     */
    private static function compileIndex(array $contributions, PanelCatalog $catalog, EvaluationFrame $frame, ?PermissionSetCache $memo = null): array
    {
        $superAdmin = false;
        $exactGrants = [];
        $exactOrders = [];
        $wildcardGrants = [];
        $wildcardOrders = [];
        $roleExact = [];
        $roleWildcards = [];
        $seenRoles = [];
        $validUntil = null;
        $cacheable = true;
        $panel = $frame->panel();
        $tenant = $frame->scope()->tenant;
        $now = $frame->now();
        $roleIndex = $catalog->roleIndex();
        $order = 0;

        foreach ($contributions as [$source, $item]) {
            [$roleDefinition, $reason] = ContributionQualifier::qualify($source, $item, $catalog, $panel, $tenant, $now, $memo);

            if ($reason !== null) {
                continue;
            }

            if ($item->expiresAt !== null && ($validUntil === null || $item->expiresAt < $validUntil)) {
                $validUntil = $item->expiresAt;
            }

            if ($item instanceof Grant) {
                $pattern = $item->pattern->local();

                if (str_ends_with($pattern, '*')) {
                    $wildcardGrants[] = $item;
                    $wildcardOrders[] = $order++;
                } else {
                    $exactGrants[$pattern][] = $item;
                    $exactOrders[$pattern][] = $order++;
                }

                continue;
            }

            if ($roleDefinition === null) {
                continue;
            }

            $roleKey = $roleDefinition['key'];

            if (isset($seenRoles[$roleKey])) {
                continue;
            }
            $seenRoles[$roleKey] = true;

            if ($roleDefinition['super_admin']) {
                $superAdmin = true;
            }

            $lookup = $roleIndex[$roleKey] ?? null;

            if ($lookup !== null) {
                foreach ($lookup['exact_map'] as $perm => $present) {
                    $roleExact[$perm] = $present;
                }

                foreach ($lookup['wildcards'] as $wc) {
                    $roleWildcards[$wc] = $wc;
                }
            }
        }

        return [[
            'super_admin' => $superAdmin,
            'exact_grants' => $exactGrants,
            'exact_orders' => $exactOrders,
            'wildcard_grants' => $wildcardGrants,
            'wildcard_orders' => $wildcardOrders,
            'role_exact' => $roleExact,
            'role_wildcards' => array_values($roleWildcards),
            'built_at' => $now,
            'valid_until' => $validUntil,
            'count' => count($contributions),
        ], $cacheable];
    }

    /**
     * @param  CompiledContributionIndex  $index
     * @return array{list<Grant>, bool, bool}
     */
    private static function matchIndex(array $index, string $permission): array
    {
        $superAdmin = $index['super_admin'];
        $exact = $index['exact_grants'][$permission] ?? [];

        if ($index['wildcard_grants'] === []) {
            $matching = $exact;
        } else {
            $matchedWildcards = [];
            $matchedWildcardOrders = [];

            foreach ($index['wildcard_grants'] as $i => $grant) {
                if (PatternMatcher::coversValidated($grant->pattern->local(), $permission)) {
                    $matchedWildcards[] = $grant;
                    $matchedWildcardOrders[] = $index['wildcard_orders'][$i];
                }
            }

            if ($matchedWildcards === []) {
                $matching = $exact;
            } elseif ($exact === []) {
                $matching = $matchedWildcards;
            } else {
                $ordered = [];

                foreach ($exact as $i => $grant) {
                    $ordered[] = [$index['exact_orders'][$permission][$i], $grant];
                }

                foreach ($matchedWildcards as $i => $grant) {
                    $ordered[] = [$matchedWildcardOrders[$i], $grant];
                }

                usort($ordered, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                $matching = array_column($ordered, 1);
            }
        }

        $qualified = $superAdmin || $matching !== [] || isset($index['role_exact'][$permission]);

        if (! $qualified && $index['role_wildcards'] !== []) {
            foreach ($index['role_wildcards'] as $pattern) {
                if (PatternMatcher::coversValidated($pattern, $permission)) {
                    $qualified = true;

                    break;
                }
            }
        }

        return [$matching, $superAdmin, $qualified];
    }

    /**
     * The contributions of the subject that qualify in the selected scope, whatever permission they cover: the same
     * checks as `qualify()` — activity, tenant, known grantable role, role scope, eligibility and grant conditions.
     *
     * @return array{EvaluationFrame, list<array{Grant|RoleContribution, CompiledRole|null}>, ?Decision}
     */
    public function qualifiedContributions(AccessRequest $request, EvaluationFrame $frame, PanelCatalog $catalog, Trace $trace): array
    {
        $qualified = [];
        [$frame, $denial] = $this->walk($request, $frame, $catalog, $trace,
            static function (Source $source, Grant|RoleContribution $item, ?array $roleDefinition) use (&$qualified): void {
                $qualified[] = [$item, $roleDefinition];
            });

        return [$frame, $denial === null ? $qualified : [], $denial];
    }

    /**
     * Reads the contributions of the subject and hands every one that passes the qualification checks to `$accept`.
     *
     * @param  Closure(Source, Grant|RoleContribution, CompiledRole|null): void  $accept
     * @param  (Closure(Source, Grant|RoleContribution, CompiledRole|null): bool)|null  $preFilter
     * @return array{EvaluationFrame, ?Decision, int}
     */
    private function walk(AccessRequest $request, EvaluationFrame $frame, PanelCatalog $catalog, Trace $trace, Closure $accept, ?Closure $preFilter = null): array
    {
        $component = 'sources';

        try {
            try {
                $contributions = $frame->readAttempt?->contributions($request, $frame, $trace);
            } catch (Throwable $error) {
                $component = $frame->readAttempt->currentSource() ?? 'sources';

                throw $error;
            }

            if ($frame->readAttempt !== null) {
                $frame = $frame->readAttempt->consumedFrame($frame);
            }

            if ($contributions === null) {
                $sources = $this->registry->runtimeSources($frame->panel()->id(), $this->container, $catalog);
                $contributions = [];
                foreach ($sources->all() as ['source' => $source]) {
                    $component = $source::class;
                    [$items, $frame] = ReadAttempt::readSource($source, $request, $frame, $trace);
                    foreach ($items as $item) {
                        $contributions[] = [$source, $item];
                    }
                }
                $acceptedScopes = $frame->sourceScopes();
                $panelId = $frame->panel()->id();
                foreach ($contributions as [$source, $item]) {
                    $component = $source::class;

                    if (($item instanceof Grant && $item->pattern->panel() !== $panelId)
                        || ($item->role !== null && $item->role->panel() !== $panelId)
                        || ! EvaluationFrame::scopeIn($item->scope, $acceptedScopes)) {
                        throw new InvalidSourceContributionException('Contribution panel or scope differs from the request.');
                    }
                }
            }
        } catch (Throwable $error) {
            $reason = $error instanceof ConsistencyException ? DecisionReason::ConsistencyError : DecisionReason::SourceError;
            $trace->error('sources', $reason->value, $component, $error);

            return [$frame, Decision::failed($reason, $frame->state(), $frame->scope(), $component), 0];
        }
        $panel = $frame->panel();
        $tenant = $frame->scope()->tenant;
        $now = $frame->now();
        $conditions = $panel->grantConditions();
        $needsBranch = ! $frame->scope()->context->isGlobal() || $conditions !== [];
        // Resolved on first use and shared by the contributions of this one walk, never across decisions.
        $roles = $resolvedConditions = [];
        $evaluator = null;
        $memo = $this->container->make(PermissionSetCache::class);

        foreach ($contributions as [$source, $item]) {
            $trace->qualifying($item);

            [$roleDefinition, $reason] = ContributionQualifier::qualify($source, $item, $catalog, $panel, $tenant, $now, $memo);

            if ($reason !== null) {
                $trace->record('contribution', $reason, $source::class);

                continue;
            }

            if ($preFilter !== null && ! $preFilter($source, $item, $roleDefinition)) {
                continue;
            }

            if ($needsBranch) {
                try {
                    $component = $source::class;
                    $role = $roleDefinition === null ? null : $roles[$roleDefinition['class']] ??= $this->container->make($roleDefinition['class']);

                    if ($role !== null && ! $role instanceof BaseRole) {
                        throw new RuntimeException('Role resolver did not return BaseRole.');
                    }
                    $branch = $frame->forContribution($item, $role);

                    try {
                        if (! $this->contributionEligible($request, $branch, $trace, $evaluator)) {
                            $trace->record('contribution', 'scope_ineligible', $source::class);

                            continue;
                        }
                    } catch (Throwable $error) {
                        $trace->error('filter', DecisionReason::AssignmentScopeFilterError->value, $source::class, $error);

                        return [$frame, Decision::deny(DecisionReason::AssignmentScopeFilterError, $frame->state(), $frame->scope(), $source::class), 0];
                    }
                    $passes = true;
                    foreach ($conditions as $n => $declared) {
                        $component = is_string($declared) ? $declared : $declared::class;
                        $condition = $resolvedConditions[$n] ??= is_string($declared) ? $this->container->make($declared) : $declared;
                        $component = is_object($condition) ? $condition::class : $component;

                        if (! $condition instanceof GrantCondition) {
                            throw new RuntimeException('Condition resolver did not return GrantCondition.');
                        }

                        $allowed = $condition->allows($item, $request, $branch);
                        $trace->record('condition', $allowed ? 'pass' : 'condition_false', $condition::class);

                        if (! $allowed) {
                            $passes = false;

                            break;
                        }
                    }
                } catch (Throwable $error) {
                    $trace->error('condition', 'condition_error', $component, $error);

                    return [$frame, Decision::deny(DecisionReason::ConditionError, $frame->state(), $frame->scope(), $component), 0];
                }

                if (! $passes) {
                    $trace->record('contribution', 'condition_false', $source::class);

                    continue;
                }
            }
            $accept($source, $item, $roleDefinition);
        }

        return [$frame, null, count($contributions)];
    }

    /**
     * Whether the grant pattern or a permission pattern of the role covers the permission: an exact pattern by O(1)
     * index lookup, only pre-extracted wildcards by prefix matching.
     *
     * @param  CompiledRole|null  $role
     * @param  array<string, RoleLookup>  $roleIndex
     * @param  array<string, bool>  $roleCovers  whether this decision's permission is already known to match the role
     */
    private static function covers(string $permission, Grant|RoleContribution $item, ?array $role, array $roleIndex, array &$roleCovers): bool
    {
        if ($item instanceof Grant) {
            return PatternMatcher::coversValidated($item->pattern->local(), $permission);
        }

        if ($role === null) {
            return false;
        }

        if (array_key_exists($role['key'], $roleCovers)) {
            return $roleCovers[$role['key']];
        }

        $lookup = $roleIndex[$role['key']] ?? null;

        if ($lookup === null) {
            return $roleCovers[$role['key']] = false;
        }

        if (isset($lookup['exact_map'][$permission])) {
            return $roleCovers[$role['key']] = true;
        }

        foreach ($lookup['wildcards'] as $pattern) {
            if (PatternMatcher::coversValidated($pattern, $permission)) {
                return $roleCovers[$role['key']] = true;
            }
        }

        return $roleCovers[$role['key']] = false;
    }

    /** @param CompiledRole|null $role */
    private function superAdmin(?array $role): bool
    {
        return $role !== null && $role['super_admin'];
    }

    /**
     * The scope eligibility of one contribution: none for a global context; a context other than the one the boundary
     * verified is verified structurally here and must pass the common check first; then the evaluator answers for the
     * contribution's runtime.
     *
     * @param  ?AssignmentScopeEvaluator  $evaluator  the evaluator of the panel, resolved once per walk
     */
    private function contributionEligible(AccessRequest $request, EvaluationFrame $branch, Trace $trace, ?AssignmentScopeEvaluator &$evaluator): bool
    {
        $context = $branch->scope()->context;

        if ($context->isGlobal()) {
            return true;
        }
        $evaluator ??= ContextIdentity::evaluator($branch->panel(), $this->container);

        $resolved = $branch->assignmentScope;

        if ($resolved === null) {
            $definition = $branch->panel()->scopeDefinition($context->type() ?? '') ?? throw new RuntimeException('Selected scope definition is missing.');
            $resolved = $definition->resolve($context);

            if ($resolved === null || ! BoundaryStage::resolvedMatches($resolved, $definition, $context, $branch->scope()->tenant)) {
                return false;
            }
            $branch = $branch->withAssignmentScope($resolved);

            if (! BoundaryStage::eligible($evaluator, $branch->scopeRuntime($request->subject(), common: true), $resolved, $branch, $branch->batchInputs, null)) {
                return false;
            }
        }

        return BoundaryStage::eligible($evaluator, $branch->scopeRuntime($request->subject()), $resolved, $branch, $branch->batchInputs, $trace);
    }
}
