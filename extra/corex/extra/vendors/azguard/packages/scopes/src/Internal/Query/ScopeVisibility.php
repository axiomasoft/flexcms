<?php

declare(strict_types=1);

namespace AzGuard\Scopes\Internal\Query;

use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Scopes\Contracts\AssignmentScopeAccessAdapter;
use AzGuard\Scopes\Contracts\AssignmentScopeFilter;
use AzGuard\Scopes\Contracts\ConfigurableAssignmentScopeDefinition;
use AzGuard\Scopes\Internal\RoleBindings;
use AzGuard\Scopes\Internal\ScopeConfiguration;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * The exact SQL form of `ScopeEligibility` for lists: definition filters for the common runtime, role-binding filters
 * for a role contribution, and the access adapter for either runtime, each in its own guarded group. A runtime without
 * a concrete context whose filters or adapter would inspect it is refused, so core specializes it per context.
 */
#[Internal]
final readonly class ScopeVisibility
{
    public function __construct(private Container $container) {}

    /**
     * A runtime without a concrete context whose filters or adapter would inspect it cannot be expressed at once: the
     * answer is false and core asks again for every context with its concrete runtime.
     *
     * @param  Builder<Model>  $contexts
     */
    public function eligibleContexts(AssignmentScopeRuntime $runtime, QueryableAssignmentScopeDefinition $definition, Builder $contexts): bool
    {
        $configurations = $runtime->role === null
            ? ($runtime->grant === null ? [$definition] : [])
            : RoleBindings::of($runtime->role, $definition, $this->container);
        $adapter = $this->declaredAdapter($runtime, $definition);
        $filtered = array_filter($configurations, static fn (AssignmentScopeDefinition $configuration): bool => self::filters($configuration) !== []) !== [];

        if ($runtime->scope->context->isGlobal() && ($adapter !== null || $filtered)) {
            return false;
        }
        $this->narrow($runtime, $definition, $configurations, $adapter, $contexts);

        return true;
    }

    /**
     * @param  list<AssignmentScopeDefinition>  $configurations
     * @param  AssignmentScopeAccessAdapter|class-string<AssignmentScopeAccessAdapter>|null  $adapter
     * @param  Builder<Model>  $contexts
     */
    private function narrow(AssignmentScopeRuntime $runtime, QueryableAssignmentScopeDefinition $definition, array $configurations,
        AssignmentScopeAccessAdapter|string|null $adapter, Builder $contexts): void
    {
        foreach ($configurations as $configuration) {
            EligibilityBuilder::apply($definition, $contexts, self::filters($configuration), $runtime, $this->container);
        }

        if ($adapter === null) {
            return;
        }
        // The adapter gets its own group: an OR inside it can never escape the filters beside it.
        EligibilityBuilder::constrain($contexts, $this->resolved($adapter), $runtime);
    }

    /** @return AssignmentScopeAccessAdapter|class-string<AssignmentScopeAccessAdapter>|null */
    private function declaredAdapter(AssignmentScopeRuntime $runtime, QueryableAssignmentScopeDefinition $definition): AssignmentScopeAccessAdapter|string|null
    {
        return ScopeConfiguration::adapters($runtime->panel)[$definition->type()] ?? null;
    }

    /**
     * A class-string adapter is made anew on every use, as the scalar path makes it for every concrete context.
     *
     * @param  AssignmentScopeAccessAdapter|class-string<AssignmentScopeAccessAdapter>  $declared
     */
    private function resolved(AssignmentScopeAccessAdapter|string $declared): AssignmentScopeAccessAdapter
    {
        return ScopeConfiguration::resolveAdapterInstance(
            $declared,
            $this->container,
            static fn (): VisibilityNotSupportedException => new VisibilityNotSupportedException('scope_adapter'),
        );
    }

    /** @return list<AssignmentScopeFilter|class-string<AssignmentScopeFilter>|(Closure(Builder<Model>, AssignmentScopeRuntime): mixed)> */
    private static function filters(AssignmentScopeDefinition $configuration): array
    {
        return $configuration instanceof ConfigurableAssignmentScopeDefinition ? $configuration->settings()->filters : [];
    }
}
