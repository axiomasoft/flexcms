<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal\Pipeline\Stages;

use AzGuard\Authorization\Internal\BatchInputs;
use AzGuard\Authorization\Internal\EvaluationFrame;
use AzGuard\Authorization\Internal\Pipeline\Trace;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Context\Internal\ContextIdentity;
use AzGuard\Context\Internal\CurrentContext;
use AzGuard\Context\Internal\RequiredTenant;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\AssignmentScopeEvaluator;
use AzGuard\Contracts\Scopes\AssignmentScopeResolver;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Contracts\Scopes\ProvidesAssignmentScope;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Contracts\Scopes\ResourceScopeResolver;
use AzGuard\Contracts\Tenancy\TenantResolver;
use AzGuard\Exceptions\Changes\TenantMismatchException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Support\ModelKey;
use AzGuard\Tenancy\TenantMode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use RuntimeException;
use Throwable;

#[Internal]
final readonly class BoundaryStage
{
    public function __construct(private Container $container, private CurrentContext $current) {}

    /** @return array{EvaluationFrame, ?Decision} */
    public function resolve(AccessRequest $request, EvaluationFrame $frame, Trace $trace, bool $structural = true): array
    {
        $panel = $frame->panel();
        $ambient = $this->current->get($panel);
        $resource = null;
        $selected = AccessScope::in(
            tenant: $request->tenant() ?? $ambient->tenant ?? TenantRef::global(),
            context: $request->context() ?? (($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) === AssignmentScopeMode::None ? null : $ambient?->context),
        );
        $frame = $frame->withScope($selected);
        $hint = $request->tenant() !== null || $request->context() !== null || $ambient !== null ? $selected : null;

        try {
            $host = RequiredTenant::host($panel, $request->tenant(), $ambient?->tenant);

            if ($host !== null) {
                $hint = AccessScope::in(tenant: $host, context: $selected->context);
            }

            if ($request->resource() !== null) {
                $resource = $this->resourceScope(resource: $request->resource(), panel: $panel, selected: $hint);

                if ($resource === null && $panel->tenants()->mode() === TenantMode::Required) {
                    return [$frame, $this->deny($frame, DecisionReason::ResourceScopeMissing)];
                }
            }
            $tenant = $host ?? $request->tenant() ?? $resource->tenant ?? $ambient?->tenant;
            $context = $request->context() ?? $resource->context
                ?? (($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) === AssignmentScopeMode::None ? null : $ambient?->context);

            if ($tenant === null && $panel->tenants()->mode() !== TenantMode::None) {
                $tenant = $this->resolveTenant($frame);
            }

            if ($context === null && ($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) !== AssignmentScopeMode::None) {
                $context = $this->resolveContext($frame);
            }
            $frame = $frame->withScope(AccessScope::in(tenant: $tenant ?? TenantRef::global(), context: $context));
        } catch (TenantMismatchException) {
            return [$frame, $this->deny($frame, DecisionReason::TenantMismatch)];
        } catch (Throwable $error) {
            $trace->error('boundary', DecisionReason::AssignmentScopeFilterError->value, 'scope', $error);

            return [$frame, $this->deny($frame, DecisionReason::AssignmentScopeFilterError)];
        }

        if ($resource !== null) {
            $ownerCandidate = $request->tenant() ?? $ambient?->tenant;

            if (($ownerCandidate !== null && ! $ownerCandidate->equals($resource->tenant))
                || ! $frame->scope()->tenant->equals($resource->tenant)) {
                return [$frame, $this->deny($frame, DecisionReason::TenantMismatch)];
            }

            if (! $frame->scope()->context->equals($resource->context)) {
                return [$frame, $this->deny($frame, DecisionReason::AssignmentScopeMismatch)];
            }
        }

        if (($denial = $this->decide($frame)) !== null) {
            return [$frame, $denial];
        }

        return $structural ? $this->structural($request, $frame, $trace) : [$frame, null];
    }

    /** @return array{EvaluationFrame, ?Decision} */
    public function structural(AccessRequest $request, EvaluationFrame $frame, Trace $trace, ?BatchInputs $inputs = null): array
    {
        $panel = $frame->panel();

        if (! $frame->scope()->context->isGlobal()) {
            $definition = $panel->scopeDefinition($frame->scope()->context->type() ?? '');

            if ($definition === null) {
                return [$frame, $this->deny($frame, DecisionReason::AssignmentScopeNotAccepted)];
            }

            try {
                $resolved = $inputs === null ? $definition->resolve($frame->scope()->context) : $inputs->scope($frame);

                if ($resolved === null) {
                    return [$frame, $this->deny($frame, DecisionReason::AssignmentScopeNotAccepted)];
                }

                if (! self::resolvedMatches($resolved, $definition, $frame->scope()->context, $frame->scope()->tenant)) {
                    return [$frame, $this->deny($frame, DecisionReason::AssignmentScopeMismatch)];
                }
                $frame = $frame->withAssignmentScope($resolved);

                if (! self::eligible(ContextIdentity::evaluator($panel, $this->container), $frame->scopeRuntime($request->subject(), common: true), $resolved, $frame, $inputs, $trace)) {
                    return [$frame, $this->deny($frame, DecisionReason::AssignmentScopeIneligible)];
                }
            } catch (Throwable $error) {
                $trace->error('filter', DecisionReason::AssignmentScopeFilterError->value, $definition::class, $error);

                return [$frame, $this->deny($frame, DecisionReason::AssignmentScopeFilterError)];
            }
        }

        return [$frame, null];
    }

    public function decide(EvaluationFrame $frame): ?Decision
    {
        $tenantPolicy = $frame->panel()->tenants();

        if ($tenantPolicy->mode() === TenantMode::Required) {
            if ($frame->scope()->tenant->isGlobal()) {
                return $this->deny($frame, DecisionReason::TenantRequired);
            }

            if ($frame->scope()->tenant->type() !== $tenantPolicy->definition()?->type()) {
                return $this->deny($frame, DecisionReason::TenantMismatch);
            }
        } elseif (! $frame->scope()->tenant->isGlobal()) {
            return $this->deny($frame, DecisionReason::TenantMismatch);
        }

        $mode = $frame->panel()->scopeDeclaration()->mode ?? AssignmentScopeMode::None;

        if ($mode === AssignmentScopeMode::Required && $frame->scope()->context->isGlobal()) {
            return $this->deny($frame, DecisionReason::AssignmentScopeRequired);
        }

        if (! $frame->scope()->context->isGlobal()
            && ($mode === AssignmentScopeMode::None || $frame->panel()->scopeDefinition($frame->scope()->context->type() ?? '') === null)) {
            return $this->deny($frame, DecisionReason::AssignmentScopeNotAccepted);
        }

        return null;
    }

    /**
     * The answer of the panel's evaluator for a structurally verified scope, from the prepared answers of a decision set
     * when there is one; no evaluator means structural eligibility only. A step `filter` names the evaluator.
     */
    public static function eligible(?AssignmentScopeEvaluator $evaluator, AssignmentScopeRuntime $runtime, ResolvedAssignmentScope $resolved,
        EvaluationFrame $frame, ?BatchInputs $inputs, ?Trace $trace): bool
    {
        if ($evaluator === null) {
            return true;
        }
        $allowed = $inputs === null ? $evaluator->allows($runtime, $resolved) : $inputs->allows($evaluator, $runtime, $resolved, $frame);
        $trace?->record('filter', $allowed ? 'pass' : 'false', $evaluator::class, null, [], $allowed ? 'pass' : 'deny');

        return $allowed;
    }

    /**
     * Verifies that a resolved assignment scope matches its reference, owner tenant, declared model class, and key.
     */
    public static function resolvedMatches(
        ResolvedAssignmentScope $resolved,
        AssignmentScopeDefinition $definition,
        AssignmentScopeRef $context,
        TenantRef $tenant,
    ): bool {
        if (! $resolved->ref->equals($context) || ! $resolved->tenant->equals($tenant)) {
            return false;
        }

        if ($resolved->record === null) {
            return true;
        }

        $model = $definition->model();

        return ($model === null || $resolved->record instanceof $model)
            && ModelKey::matches($resolved->record, $context->id() ?? '');
    }

    /**
     * The tenant and assignment scope a resource reports in the panel: its declared resolver, `ProvidesAccessScope`,
     * or `ProvidesAssignmentScope` in a panel without tenants; null when the panel cannot place the resource.
     */
    public function resourceScope(object $resource, Panel $panel, ?AccessScope $selected = null): ?AccessScope
    {
        foreach ($panel->resourceScopes() as $class => $declared) {
            if (! $resource instanceof $class) {
                continue;
            }
            $resolver = is_string($declared) ? $this->container->make($declared) : $declared;

            if (! $resolver instanceof ResourceScopeResolver) {
                throw new RuntimeException('Resource resolver does not implement ResourceScopeResolver.');
            }

            return $resolver->resolve($resource, $selected);
        }

        if ($resource instanceof ProvidesAccessScope) {
            return $resource->azguardScope();
        }

        if ($panel->tenants()->mode() === TenantMode::None && $resource instanceof ProvidesAssignmentScope) {
            return AccessScope::in(tenant: TenantRef::global(), context: $resource->azguardAssignmentScope());
        }

        return null;
    }

    private function resolveTenant(EvaluationFrame $frame): ?TenantRef
    {
        foreach ($frame->panel()->tenantResolvers() as $declared) {
            $resolver = is_string($declared) ? $this->container->make($declared) : $declared;

            if (! $resolver instanceof TenantResolver) {
                throw new RuntimeException('Tenant resolver does not implement TenantResolver.');
            }
            $tenant = $resolver->resolve($this->container->make(Request::class));

            if ($tenant !== null) {
                return $tenant;
            }
        }

        return null;
    }

    private function resolveContext(EvaluationFrame $frame): ?AssignmentScopeRef
    {
        foreach ($frame->panel()->scopeResolvers() as $declared) {
            $resolver = is_string($declared) ? $this->container->make($declared) : $declared;

            if (! $resolver instanceof AssignmentScopeResolver) {
                throw new RuntimeException('Assignment scope resolver does not implement AssignmentScopeResolver.');
            }
            $context = $resolver->resolve($this->container->make(Request::class));

            if ($context !== null) {
                return $context;
            }
        }

        return null;
    }

    private function deny(EvaluationFrame $frame, DecisionReason $reason): Decision
    {
        return Decision::deny(reason: $reason, state: $frame->state(), scope: $frame->scope());
    }
}
