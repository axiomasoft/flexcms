<?php

declare(strict_types=1);

namespace AzGuard\Sources\Relation;

use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Catalog\PermissionCatalog;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\BatchesRoleGrants;
use AzGuard\Contracts\Sources\DescribesSchema;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\PanelAwareSource;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\SourceDescription;
use AzGuard\Contracts\Sources\ValidatesCatalog;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Changes\UnknownRoleException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Sources\Relation\Internal\RelationBinding;
use AzGuard\Sources\Relation\Internal\RelationScopeQuery;
use AzGuard\Support\ModelKey;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Raw roles from membership on a host entity. The engine expands and qualifies the roles.
 */
#[Api(since: '1.0')]
final class RelationSource implements BatchesRoleGrants, DescribesSchema, FiltersQueries, PanelAwareSource, ValidatesCatalog
{
    private ?RelationBinding $binding = null;

    private ?string $panelId = null;

    /**
     * @param  class-string<Model>|AssignmentScopeDefinition  $model
     * @param  string|Closure(Model): ?string  $role
     * @param  (Closure(Builder<Model>): mixed)|null  $scope
     */
    private function __construct(
        private readonly string|AssignmentScopeDefinition $model,
        private readonly string $via,
        private readonly string|Closure $role,
        private readonly ?Closure $scope,
        private readonly ?string $name = null,
    ) {}

    /** @param class-string<Model>|AssignmentScopeDefinition $model a model class registered by a panel scope, or its descriptor
     * @param  string|Closure(Model): ?string  $role  static role, pivot.role or callback receiving the pivot/related model
     * @param  (Closure(Builder<Model>): mixed)|null  $scope  grouped narrowing of the related-root query
     * @param  string|null  $name  tells apart two sources of one scope type on a panel (`members` and `lead` of a project): the
     *                             source id becomes `relation:<type>:<name>`, lowercase letters, digits, `_` and `-`
     */
    public static function make(string|AssignmentScopeDefinition $model, string $via, string|Closure $role, ?Closure $scope = null, ?string $name = null): self
    {
        return new self($model, $via, $role, $scope, $name);
    }

    public function bindPanel(string $panel): void
    {
        if ($this->panelId !== null && $this->panelId !== $panel) {
            throw new DefinitionException('A RelationSource instance belongs to one panel; create a separate source for each panel.');
        }

        $this->panelId = $panel;
    }

    /**
     * @param  list<AssignmentScopeDefinition>  $definitions  the declared queryable definitions of the panel
     */
    #[Internal('Binds the source to a queryable scope type the panel declares; the model-class shortcut picks it.')]
    public function bind(string $panel, array $definitions = []): void
    {
        $this->bindPanel($panel);

        $definition = $this->model instanceof AssignmentScopeDefinition ? $this->model : null;

        if (! $definition instanceof AssignmentScopeDefinition) {
            foreach ($definitions as $candidate) {
                if ($candidate->model() !== $this->model) {
                    continue;
                }

                if ($definition !== null && ($definition->type() !== $candidate->type() || $definition::class !== $candidate::class)) {
                    throw new DefinitionException('RelationSource model '.$this->model.' has multiple panel scope definitions; pass the intended AssignmentScopeDefinition explicitly.');
                }
                $definition = $candidate;
            }
        }

        if ($definition === null) {
            throw new DefinitionException('RelationSource model '.get_debug_type($this->model).' has no declared queryable assignment scope of panel '.$panel.': declare its definition in the scope declaration of the panel (ScopesPlugin or assignmentScopes()).');
        }
        $declared = false;

        foreach ($definitions as $candidate) {
            $declared = $declared || ($candidate->type() === $definition->type() && $candidate::class === $definition::class);
        }

        if (! $declared) {
            throw new DefinitionException('RelationSource scope type '.$definition->type().' is not a declared queryable assignment scope of panel '.$panel.'.');
        }

        $pivotColumn = $this->pivotColumn();
        $this->binding = RelationBinding::make($definition, $this->via, $pivotColumn ?? false, $this->name);
    }

    public function validateCatalog(Panel $panel, PermissionCatalog $catalog): void
    {
        if (! $catalog instanceof PanelCatalog) {
            throw new InvalidArgumentException('RelationSource catalog validation requires an internal PanelCatalog instance.');
        }

        $this->validatePanelCatalog($catalog);
    }

    #[Internal('Validates against the final catalog, including a restored catalog cache.')]
    public function validatePanelCatalog(PanelCatalog $catalog): void
    {
        if (! is_string($this->role) || $this->pivotColumn() !== null) {
            return;
        }

        try {
            RoleKey::of($catalog->panel(), $this->role);
        } catch (Throwable $error) {
            throw new DefinitionException('RelationSource "'.$this->id().'" needs a valid static role key; got '.json_encode($this->role).'.', previous: $error);
        }

        if (! isset($catalog->roles()[$this->role])) {
            throw new UnknownRoleException('RelationSource "'.$this->id().'" names the unknown static role "'.$this->role.'" in panel "'.$catalog->panel().'"; declare this PHP role in the panel or use a membership role callback.');
        }
    }

    public function id(): string
    {
        return $this->binding->id ?? ($this->model instanceof AssignmentScopeDefinition
            ? RelationBinding::identity($this->model->type(), $this->name)
            : throw new DefinitionException('Attach RelationSource model '.$this->model.' to its panel before reading the normalized source id.'));
    }

    public function volatility(): Volatility
    {
        return Volatility::Volatile;
    }

    public function describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription
    {
        return new SourceDescription($this->id(), self::class, [ProvidesRoleGrants::class, FiltersQueries::class, DescribesSchema::class], false, label: 'Relation');
    }

    /** @param list<AccessScope> $scopes
     * @return list<RoleContribution>
     */
    public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        return $this->roleGrantsMany([$subject], $scopes, $context)[$subject->key()] ?? [];
    }

    /**
     * @param  list<SubjectRef>  $subjects
     * @param  list<AccessScope>  $scopes
     * @return array<string, list<RoleContribution>>
     */
    public function roleGrantsMany(array $subjects, array $scopes, EvaluationContext $context): array
    {
        $binding = $this->bound($context->panel());
        $acceptedById = [];
        foreach ($subjects as $subject) {
            if ($this->acceptsSubject($binding, $subject)) {
                $acceptedById[$subject->id()] = $subject;
            }
        }

        $resolved = $this->resolveRequestedScopes($binding, $scopes);

        // A global scalar check never enumerates entity memberships.
        if ($acceptedById === [] || $resolved === []) {
            return [];
        }

        $subjectIds = array_values(array_map(static fn (SubjectRef $subject): string => $subject->id(), $acceptedById));
        $query = $this->query($binding, $subjectIds);
        ModelKey::where($query, array_map(static fn (AccessScope $scope): ?string => $scope->context->id(), array_values($resolved)));

        return $this->contributionsMany($binding, $query, $acceptedById, $context, $resolved);
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @return array<string, AccessScope>
     */
    private function resolveRequestedScopes(RelationBinding $binding, array $scopes): array
    {
        $requested = $resolved = [];
        foreach ($scopes as $scope) {
            if ($scope->context->isGlobal() || $scope->context->type() !== $binding->definition->type()) {
                continue;
            }
            $requested[$scope->context->key()][] = $scope;
        }

        foreach ($requested as $key => $pairs) {
            $scope = $pairs[0];
            $owner = $binding->definition->resolve($scope->context);

            if (! $owner instanceof ResolvedAssignmentScope) {
                continue;
            }

            if (! $owner->ref->equals($scope->context)) {
                throw new InvalidSourceContributionException('RelationSource descriptor resolved a different assignment-scope reference.');
            }

            if ($owner->record instanceof Model && (! $owner->record instanceof $binding->model
                || (! is_int($owner->record->getKey()) && ! is_string($owner->record->getKey()))
                || IdentityCodec::canonicalId($owner->record->getKey()) !== $scope->context->id())) {
                throw new InvalidSourceContributionException('RelationSource descriptor resolved a record with a different model or key.');
            }
            foreach ($pairs as $pair) {
                if ($pair->tenant->equals($owner->tenant)) {
                    $resolved[$key] = AccessScope::in($owner->tenant, $owner->ref);

                    break;
                }
            }
        }

        return $resolved;
    }

    public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): AssignmentScopeSelection
    {
        IdentityCodec::assertTypeAlias($contextType);

        if ($key->panel() !== $context->panel()->id()) {
            throw new InvalidSourceContributionException('RelationSource selection permission belongs to another panel.');
        }
        $binding = $this->bound($context->panel());

        if ($contextType !== $binding->definition->type() || ! $this->acceptsSubject($binding, $subject)) {
            return AssignmentScopeSelection::nowhere();
        }

        $contributions = $this->contributionsMany($binding, $this->query($binding, [$subject->id()]), [$subject->id() => $subject], $context, null)[$subject->key()] ?? [];
        $refs = [];
        foreach ($contributions as $contribution) {
            $refs[$contribution->scope->context->key()] = $contribution->scope->context;
        }

        return AssignmentScopeSelection::in(array_values($refs), $contributions);
    }

    private function bound(Panel $panel): RelationBinding
    {
        if (! $this->binding instanceof RelationBinding) {
            $this->bind($panel->id(), array_values(array_filter($panel->scopeDeclaration()->definitions ?? [],
                static fn (AssignmentScopeDefinition $definition): bool => $definition instanceof QueryableAssignmentScopeDefinition)));
        }

        if ($this->panelId !== $panel->id()) {
            throw new InvalidSourceContributionException('RelationSource was read for a different panel.');
        }

        return $this->binding ?? throw new DefinitionException('RelationSource must be bound before reading memberships.');
    }

    private function acceptsSubject(RelationBinding $binding, SubjectRef $subject): bool
    {
        return $binding->relation()->getRelated()->getMorphClass() === $subject->type();
    }

    /**
     * @param  list<string>  $subjectIds
     * @return Builder<Model>
     */
    private function query(RelationBinding $binding, array $subjectIds): Builder
    {
        $query = clone $binding->definition->query();

        if ($query->getModel()::class !== $binding->model) {
            throw new InvalidSourceContributionException('RelationSource descriptor query no longer targets its declared model.');
        }

        $query->whereHas($binding->via, static function (Builder $membership) use ($subjectIds): void {
            ModelKey::where($membership, $subjectIds);
        });

        if ($this->scope instanceof Closure) {
            $narrow = RelationScopeQuery::forPredicates($query);
            $before = RelationScopeQuery::structure($narrow);
            ($this->scope)($narrow);

            if (RelationScopeQuery::structure($narrow) !== $before) {
                throw new InvalidSourceContributionException('RelationSource scope callback may only narrow grouped WHERE predicates; it cannot change the query structure.');
            }
            $query->getQuery()->addNestedWhereQuery($narrow->getQuery());
        }

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, SubjectRef>  $acceptedById
     * @param  array<string, AccessScope>|null  $requested  null enumerates the selected tenant
     * @return array<string, list<RoleContribution>>
     */
    private function contributionsMany(RelationBinding $binding, Builder $query, array $acceptedById, EvaluationContext $context, ?array $requested): array
    {
        // Bound roots before hydration/eager loading, including foreign-tenant and null-role rows.
        // A descriptor may narrow this further; exceeding the budget refuses the whole selection.
        $limit = $query->getQuery()->limit;
        $query->getQuery()->limit($limit === null ? 10001 : min($limit, 10001));
        $query->setEagerLoads([]);
        $records = $query->get();

        if ($records->count() > 10000) {
            throw new InvalidSourceContributionException('RelationSource exceeds the 10000 related-root selection budget.');
        }
        $subjectIds = array_values(array_map(static fn (SubjectRef $subject): string => $subject->id(), $acceptedById));
        $records->load([$binding->via => function (Relation $membership) use ($subjectIds): void {
            ModelKey::where($membership->getQuery(), $subjectIds);
            $membership->getQuery()->setEagerLoads([]);
            $membership->getQuery()->getQuery()->limit(10001);

            $pivotColumn = $this->pivotColumn();

            if ($membership instanceof BelongsToMany && $pivotColumn !== null) {
                $membership->withPivot($pivotColumn);
            }
        }]);

        $memberCount = 0;
        foreach ($records as $record) {
            $loaded = $record->getRelation($binding->via);
            $memberCount += $loaded instanceof Collection ? $loaded->count() : ($loaded === null ? 0 : 1);
        }

        if ($memberCount > 10000) {
            throw new InvalidSourceContributionException('RelationSource exceeds the 10000 membership selection budget.');
        }
        $expectedMorph = $binding->relation()->getRelated()->getMorphClass();
        $itemsBySubject = [];
        $totalItems = 0;
        foreach ($records as $record) {
            $id = $record->getKey();

            if (! is_int($id) && ! is_string($id)) {
                throw new InvalidSourceContributionException('RelationSource entity needs an integer or string key.');
            }
            $ref = AssignmentScopeRef::of($binding->definition->type(), $id);

            if ($requested !== null) {
                $scope = $requested[$ref->key()] ?? null;

                if ($scope === null) {
                    continue;
                }
            } else {
                $tenant = $binding->definition->tenantOf($record);

                if (! $tenant->equals($context->scope()->tenant)) {
                    continue;
                }
                $scope = AccessScope::in($tenant, $ref);
            }

            $loaded = $record->getRelation($binding->via);
            $members = $loaded instanceof Collection ? $loaded->all() : ($loaded === null ? [] : [$loaded]);
            foreach ($members as $member) {
                if (! $member instanceof Model || $member->getMorphClass() !== $expectedMorph
                    || (! is_int($member->getKey()) && ! is_string($member->getKey()))) {
                    throw new InvalidSourceContributionException('RelationSource eager membership differs from the requested subject.');
                }
                $subject = $acceptedById[IdentityCodec::canonicalId($member->getKey())] ?? null;

                if ($subject === null) {
                    throw new InvalidSourceContributionException('RelationSource eager membership differs from the requested subject.');
                }
                $role = $this->membershipRole($binding, $member);

                if ($role === null) {
                    continue;
                }

                if ($totalItems >= 10000) {
                    throw new InvalidSourceContributionException('RelationSource exceeds the 10000 assignment witness budget.');
                }
                $itemsBySubject[$subject->key()][] = RoleContribution::of(RoleKey::of($context->panel()->id(), $role), $scope, $binding->id, 'relation');
                $totalItems++;
            }
        }

        return $itemsBySubject;
    }

    private function membershipRole(RelationBinding $binding, Model $member): ?string
    {
        $value = $member;

        if ($binding->pivotAccessor !== null) {
            $value = $member->getRelation($binding->pivotAccessor);

            if (! $value instanceof Model) {
                throw new InvalidSourceContributionException('RelationSource membership is missing its eager-loaded pivot.');
            }
        }
        $pivotColumn = $this->pivotColumn();
        $role = $this->role instanceof Closure ? ($this->role)($value)
            : ($pivotColumn !== null ? $value->getAttribute($pivotColumn) : $this->role);

        if ($role !== null && ! is_string($role)) {
            $label = $pivotColumn !== null ? 'pivot.'.$pivotColumn : 'role callback';

            throw new InvalidSourceContributionException('RelationSource role callback or '.$label.' must return a string role key or null.');
        }

        return $role;
    }

    private function pivotColumn(): ?string
    {
        if (! is_string($this->role) || ! str_starts_with($this->role, 'pivot.')) {
            return null;
        }

        $column = substr($this->role, 6);

        if ($column === '' || preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $column) !== 1) {
            throw new DefinitionException('RelationSource pivot role column "'.$this->role.'" must name a valid pivot column such as "pivot.role".');
        }

        return $column;
    }
}
