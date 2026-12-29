<?php

declare(strict_types=1);

namespace AzGuard\Panels;

use AzGuard\Context\AssignmentScopeDeclaration;
use AzGuard\Contracts\Authorization\AfterHook;
use AzGuard\Contracts\Authorization\BeforeHook;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Changes\ChangeParticipant;
use AzGuard\Contracts\Changes\ChangePipe;
use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Contracts\Scopes\AssignmentScopeResolver;
use AzGuard\Contracts\Scopes\ResourceScopeResolver;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Contracts\Tenancy\TenantResolver;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\RegistryFrozenException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\BeforeResult;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Grammar\PermissionGrammar;
use AzGuard\Panels\Internal\CanonicalMetadata;
use AzGuard\Panels\Internal\PanelRecipe;
use AzGuard\Policies\PolicyBinding;
use AzGuard\Roles\BaseRole;
use AzGuard\Schema\Field;
use AzGuard\Schema\FieldTarget;
use AzGuard\Tenancy\TenantPolicy;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use ReflectionClass;
use ReflectionEnum;
use UnitEnum;

/**
 * Describes a panel inside `PanelProvider::panel()` and in `configure` callbacks.
 *
 * Every call is written to the panel recipe together with its origin; the builder exposes nothing to read back.
 * Once the panel is compiled the builder is sealed and any further call throws `RegistryFrozenException`.
 *
 * @phpstan-import-type PipeClosure from ChangePipe
 */
#[Api(since: '1.0')]
final class PanelBuilder
{
    private readonly PanelRecipe $recipe;

    #[Internal('built by the panel registry')]
    public function __construct(object $recipe)
    {
        if (! $recipe instanceof PanelRecipe) {
            throw new InvalidArgumentException('PanelBuilder requires an internal PanelRecipe instance.');
        }
        $this->recipe = $recipe;
    }

    /**
     * Optional: the id always comes from `PanelProvider::getId()` and a different value is rejected.
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function id(string $id): static
    {
        if ($id !== $this->recipe->panelId()) {
            throw new DefinitionException(
                'Panel "'.$this->recipe->panelId().'" cannot take the id "'.$id.'": the id is the value of getId() of its provider.',
            );
        }

        return $this->record(PanelRecipe::ID, $id);
    }

    /**
     * @throws RegistryFrozenException
     */
    public function label(string $label): static
    {
        return $this->record(PanelRecipe::LABEL, $label);
    }

    /**
     * @throws RegistryFrozenException
     */
    public function description(?string $description): static
    {
        return $this->record(PanelRecipe::DESCRIPTION, $description);
    }

    /**
     * Makes the panel the default one for its subject models.
     *
     * @throws RegistryFrozenException
     */
    public function default(bool $default = true): static
    {
        return $this->record(PanelRecipe::DEFAULT, $default);
    }

    /**
     * Prefix of permission names of the panel: `true` is the panel id, a string is one custom segment, `false`
     * turns the prefix off.
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function resourcePrefix(string|bool $prefix = true): static
    {
        if (is_string($prefix) && ! PermissionGrammar::isSegment($prefix)) {
            throw $this->invalid('resourcePrefix() expects one name segment such as "backoffice", got '.self::describe($prefix));
        }

        return $this->record(PanelRecipe::RESOURCE_PREFIX, $prefix);
    }

    /**
     * Declares subject models of the panel; repeated calls add models.
     *
     * @param  class-string<Model>|list<class-string<Model>>  $model
     * @param  string|null  $guard  Laravel auth guard the current subject is taken from; it is not a panel id
     * @param  string|null  $directory  class of the directory that looks subjects up for interfaces
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function for(string|array $model, ?string $guard = null, ?string $directory = null): static
    {
        $models = self::input(is_array($model) ? $model : [$model]);

        if ($models === [] || ! array_is_list($models)) {
            throw $this->invalid('for() expects a model class or a non-empty list of model classes');
        }

        if ($guard === '' || $directory === '') {
            throw $this->invalid('for() expects a non-empty guard and directory when they are given');
        }

        $subjects = [];

        foreach ($models as $class) {
            if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
                throw $this->invalid('for() expects Eloquent model classes, got '.self::describe($class));
            }

            $subjects[] = ['model' => ltrim($class, '\\'), 'guard' => $guard, 'directory' => $directory];
        }

        return $this->record(PanelRecipe::SUBJECTS, $subjects);
    }

    /**
     * Middleware that runs when a request enters the panel; repeated calls add middleware.
     *
     * @param  list<string>  $middleware
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function middleware(array $middleware): static
    {
        $names = [];

        foreach (self::input($middleware) as $name) {
            if (! is_string($name) || $name === '') {
                throw $this->invalid('middleware() expects middleware names or classes, got '.self::describe($name));
            }

            $names[] = $name;
        }

        return $this->record(PanelRecipe::MIDDLEWARE, $names);
    }

    /**
     * Permission required to enter the panel in addition to being its subject; `null` removes the requirement.
     *
     * @throws RegistryFrozenException
     */
    public function entry(string|UnitEnum|null $permission): static
    {
        return $this->record(PanelRecipe::ENTRY, $permission);
    }

    /**
     * Response to a denied entry: a closure or a redirect target; `null` keeps the 403 response.
     *
     * @param  (Closure(mixed...): mixed)|string|null  $response
     *
     * @throws RegistryFrozenException
     */
    public function onDenied(Closure|string|null $response): static
    {
        return $this->record(PanelRecipe::ON_DENIED, $response);
    }

    /**
     * Strict mode: every route action of the panel must declare a permission check or opt out explicitly.
     *
     * @throws RegistryFrozenException
     */
    public function requireRouteChecks(bool $require = true): static
    {
        return $this->record(PanelRecipe::REQUIRE_ROUTE_CHECKS, $require);
    }

    /**
     * Adds permission definitions: string-backed enum classes, source objects and names of registered sources.
     *
     * A string is never a permission name here: it is an enum class or the name of a registered source. Repeated
     * calls add definitions and the same enum class is kept once.
     *
     * @param  list<Source|class-string<BackedEnum>|string>  $definitions
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function permissions(array $definitions): static
    {
        return $this->record(PanelRecipe::PERMISSIONS, array_map($this->definition(...), array_values(self::input($definitions))));
    }

    /**
     * Adds code roles to the panel; the same class is kept once.
     *
     * @param  list<class-string<BaseRole>>  $roles
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function roles(array $roles): static
    {
        $classes = [];

        foreach (self::input($roles) as $role) {
            if (! is_string($role) || ! is_subclass_of($role, BaseRole::class)) {
                throw $this->invalid('roles() expects classes that extend '.BaseRole::class.', got '.self::describe($role));
            }

            $classes[] = ltrim($role, '\\');
        }

        return $this->record(PanelRecipe::ROLES, $classes);
    }

    /**
     * Adds a directory whose permissions, policies, roles and scopes join the panel folder.
     *
     * The namespace is the namespace of that directory. Omit it and each file is accepted when its own
     * namespace ends with the directory path under the discovered root.
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function discover(string $path, ?string $namespace = null): static
    {
        if ($path === '' || ! is_dir($path)) {
            throw $this->invalid('discover() expects a directory, got '.json_encode($path));
        }

        return $this->record(PanelRecipe::DISCOVER, [[
            'path' => $path,
            'namespace' => $namespace === null || $namespace === '' ? null : trim($namespace, '\\'),
        ]]);
    }

    /**
     * Adds policy bindings: a policy class is read from its `#[Decides]` methods, and a binding names
     * the permission whose method must exist.
     *
     * @param  list<PolicyBinding|class-string>  $bindings
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function policies(array $bindings): static
    {
        $declared = [];

        foreach (self::input($bindings) as $binding) {
            if ($binding instanceof PolicyBinding) {
                $declared[] = $binding;

                continue;
            }

            if (is_string($binding) && $binding !== '' && class_exists($binding)) {
                $declared[] = ltrim($binding, '\\');

                continue;
            }

            throw $this->invalid('policies() expects policy classes or '.PolicyBinding::class.' objects, got '.self::describe($binding));
        }

        return $this->record(PanelRecipe::POLICIES, $declared);
    }

    /**
     * Groups, icons and labels for interfaces; the options never affect a decision.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws RegistryFrozenException
     */
    public function presentation(array $options): static
    {
        return $this->record(PanelRecipe::PRESENTATION, $options);
    }

    /**
     * @param  list<Field>  $fields
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function fields(FieldTarget $target, array $fields): static
    {
        foreach (self::input($fields) as $field) {
            if (! $field instanceof Field) {
                throw $this->invalid('fields() expects Field objects, got '.self::describe($field));
            }
        }

        return $this->record(PanelRecipe::FIELDS.'.'.$target->value, $fields);
    }

    /**
     * Adds hooks that run before the sources and may short-circuit the decision.
     *
     * @param  list<BeforeHook|class-string<BeforeHook>|Closure(AccessRequest, EvaluationContext): BeforeResult>|BeforeHook|class-string<BeforeHook>|Closure(AccessRequest, EvaluationContext): BeforeResult  $hooks
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function before(array|BeforeHook|Closure|string $hooks): static
    {
        return $this->hooks(PanelRecipe::BEFORE, 'before', is_array($hooks) ? $hooks : [$hooks]);
    }

    /**
     * Adds restrictions; a restriction can only forbid.
     *
     * @param  array<mixed>  $restrictions
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function restrictions(array $restrictions): static
    {
        return $this->hooks(PanelRecipe::RESTRICTIONS, 'restrictions', $restrictions);
    }

    /**
     * Adds hooks that observe a finished decision.
     *
     * @param  list<AfterHook|class-string<AfterHook>|Closure(AccessRequest, EvaluationContext, Decision): void>|AfterHook|class-string<AfterHook>|Closure(AccessRequest, EvaluationContext, Decision): void  $hooks
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function after(array|AfterHook|Closure|string $hooks): static
    {
        return $this->hooks(PanelRecipe::AFTER, 'after', is_array($hooks) ? $hooks : [$hooks]);
    }

    /**
     * Adds pipes every change of grants passes through.
     *
     * @param  list<ChangePipe|class-string<ChangePipe>|PipeClosure>  $pipes
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function changing(array $pipes): static
    {
        return $this->hooks(PanelRecipe::CHANGING, 'changing', $pipes);
    }

    /**
     * Adds participants of the write operations: each appends rows to its own declared tables inside the transaction
     * of an operation that changed something, in the order they are declared. Only a panel with the database writer
     * takes participants.
     *
     * @param  list<ChangeParticipant|class-string<ChangeParticipant>>  $participants
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function participants(array $participants): static
    {
        $participants = self::input($participants);

        foreach ($participants as $participant) {
            if (! $participant instanceof ChangeParticipant && (! is_string($participant) || ! is_subclass_of($participant, ChangeParticipant::class))) {
                throw $this->invalid('participants() expects '.ChangeParticipant::class.' objects or class names, got '.self::describe($participant));
            }
        }

        return $this->record(PanelRecipe::PARTICIPANTS, array_values($participants));
    }

    /**
     * Adds participants only when the compiled panel has a database writer; read-only panels ignore them.
     *
     * @param  list<ChangeParticipant|class-string<ChangeParticipant>>  $participants
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    #[Internal('used by container-tag auto-discovery so read-only panels are not rejected')]
    public function participantsWhenWritable(array $participants): static
    {
        $participants = self::input($participants);

        foreach ($participants as $participant) {
            if (! $participant instanceof ChangeParticipant && (! is_string($participant) || ! is_subclass_of($participant, ChangeParticipant::class))) {
                throw $this->invalid('participants() expects '.ChangeParticipant::class.' objects or class names, got '.self::describe($participant));
            }
        }

        return $this->record(PanelRecipe::WRITABLE_PARTICIPANTS, array_values($participants));
    }

    /**
     * Adds conditions a grant must meet to apply; conditions of one grant are joined with AND.
     *
     * @param  array<mixed>  $conditions
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function grantConditions(array $conditions): static
    {
        return $this->hooks(PanelRecipe::GRANT_CONDITIONS, 'grantConditions', $conditions);
    }

    /**
     * Adds health checks of the panel.
     *
     * @param  array<mixed>  $checks
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function doctorChecks(array $checks): static
    {
        return $this->hooks(PanelRecipe::DOCTOR_CHECKS, 'doctorChecks', $checks);
    }

    /**
     * Typed readonly module options, one object per class per panel; read them with `Panel::options(Class)`.
     *
     * The object must be `readonly` and hold no model, query builder, request, container or bound closure. A layer
     * (provider, a plugin, `configure`) gives one object of a class; between layers the usual precedence decides.
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function options(object $options): static
    {
        if (! new ReflectionClass($options)->isReadOnly()) {
            throw $this->invalid('options() expects a readonly object, got '.$options::class);
        }
        $origin = $this->recipe->origin();

        foreach ($this->recipe->records() as $record) {
            if ($record['setting'] === PanelRecipe::OPTIONS && $record['origin'] === $origin && is_object($record['value']) && $options::class === $record['value']::class) {
                throw $this->invalid('options() takes one object of '.$options::class.' per layer');
            }
        }

        try {
            CanonicalMetadata::assertOptions($options);
        } catch (DefinitionException $error) {
            throw $this->invalid('options() '.$options::class.': '.rtrim($error->getMessage(), '.'));
        }

        return $this->record(PanelRecipe::OPTIONS, $options);
    }

    /**
     * The id of the panel this builder describes.
     */
    public function panelId(): string
    {
        return $this->recipe->panelId();
    }

    /**
     * Cache of permission sets; an argument left null is not set here and comes from a lower layer.
     *
     * @param  string|null  $store  name of a Laravel cache store
     * @param  int|null  $ttl  seconds a permission set stays in the store
     * @param  int|null  $generation  part of every cache key; raising it drops the cached sets of the panel
     *
     * @throws RegistryFrozenException
     */
    public function cache(?string $store = null, ?int $ttl = null, ?int $generation = null): static
    {
        foreach ([PanelSettings::CACHE_STORE => $store, PanelSettings::CACHE_TTL => $ttl, PanelSettings::CACHE_GENERATION => $generation] as $setting => $value) {
            if ($value !== null) {
                $this->recipe->record($setting, $value);
            }
        }

        return $this;
    }

    /**
     * Disables cross-request permission-set caching for this panel, overriding any configured default store.
     *
     * @throws RegistryFrozenException
     */
    public function withoutCache(): static
    {
        return $this->record(PanelSettings::CACHE_STORE, null);
    }

    /**
     * Whether every authorization check dispatches a decision trace event for diagnostics.
     *
     * @throws RegistryFrozenException
     */
    public function traceDecisions(bool $trace = true): static
    {
        return $this->record(PanelSettings::TRACE_DECISIONS, $trace);
    }

    /**
     * Which connection decisions read from and how often the state version is re-read.
     *
     * @throws RegistryFrozenException
     */
    public function consistency(Reads $reads = Reads::Primary, StateRefresh $refresh = StateRefresh::Request): static
    {
        return $this->record(PanelSettings::READS, $reads)->record(PanelSettings::STATE_REFRESH, $refresh);
    }

    /**
     * Sets which database connection authorization decisions read from without setting `stateRefresh()`.
     *
     * @throws RegistryFrozenException
     */
    public function reads(Reads $reads): static
    {
        return $this->record(PanelSettings::READS, $reads);
    }

    /**
     * Sets how often the panel state version is re-read without setting `reads()`.
     *
     * @throws RegistryFrozenException
     */
    public function stateRefresh(StateRefresh $refresh): static
    {
        return $this->record(PanelSettings::STATE_REFRESH, $refresh);
    }

    public function tenants(TenantPolicy $policy): static
    {
        return $this->record(PanelRecipe::TENANTS, $policy);
    }

    /**
     * Custom subject resolver that converts subject values to references and loads subject models for this panel.
     *
     * @param  SubjectResolver|class-string<SubjectResolver>  $resolver
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function subjectResolver(SubjectResolver|string $resolver): static
    {
        return $this->record(PanelRecipe::SUBJECT_RESOLVER, $this->subjectResolverValue($resolver));
    }

    /**
     * Contributes to the assignment scope declaration of the panel. The mode is taken from the highest layer (the
     * provider, then plugins, then `configure`); definitions and directories of every layer are merged, a scope type
     * declared twice must keep its structure, and two layers cannot name different directories for one type or
     * different evaluators. `ScopesPlugin` contributes through this method.
     *
     * @throws RegistryFrozenException
     */
    public function assignmentScopes(AssignmentScopeDeclaration $declaration): static
    {
        return $this->record(PanelRecipe::SCOPES, $declaration);
    }

    /**
     * Adds resolvers of the current tenant, tried in the order they were added.
     *
     * @param  list<TenantResolver|class-string<TenantResolver>>  $resolvers
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function tenantResolvers(array $resolvers): static
    {
        return $this->record(
            PanelRecipe::TENANT_RESOLVERS,
            array_map(fn (mixed $resolver): object|string => $this->resolver('tenantResolvers', $resolver, TenantResolver::class), array_values(self::input($resolvers))),
        );
    }

    /**
     * Adds resolvers of the current assignment scope, tried in the order they were added.
     *
     * @param  list<AssignmentScopeResolver|class-string<AssignmentScopeResolver>>  $resolvers
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function scopeResolvers(array $resolvers): static
    {
        return $this->record(
            PanelRecipe::SCOPE_RESOLVERS,
            array_map(fn (mixed $resolver): object|string => $this->resolver('scopeResolvers', $resolver, AssignmentScopeResolver::class), array_values(self::input($resolvers))),
        );
    }

    /**
     * Adds resolvers that tell which tenant and assignment scope a resource belongs to, keyed by resource model.
     *
     * @param  array<class-string<Model>, ResourceScopeResolver|class-string<ResourceScopeResolver>>  $resolvers
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function resourceScopes(array $resolvers): static
    {
        $scopes = [];

        foreach (self::input($resolvers) as $resource => $resolver) {
            if (! is_string($resource) || ! is_subclass_of($resource, Model::class)) {
                throw $this->invalid('resourceScopes() expects Eloquent model classes as keys, got '.self::describe($resource));
            }

            $scopes[] = [
                'resource' => ltrim($resource, '\\'),
                'resolver' => $this->resolver('resourceScopes', $resolver, ResourceScopeResolver::class),
            ];
        }

        return $this->record(PanelRecipe::RESOURCE_SCOPES, $scopes);
    }

    /**
     * Attaches plugins to the panel; repeated calls add plugins and they register in the order they were attached.
     *
     * A class is created by the container. Every panel works with its own copy of a plugin.
     *
     * @param  list<Plugin|class-string<Plugin>>  $plugins
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function plugins(array $plugins): static
    {
        return $this->record(
            PanelRecipe::PLUGINS,
            array_map(fn (mixed $plugin): object|string => $this->resolver('plugins', $plugin, Plugin::class), array_values(self::input($plugins))),
        );
    }

    /**
     * Keeps plugins that `configurePanels()` attaches to every panel off this panel; an id that is not attached is
     * ignored.
     *
     * @param  list<string>  $pluginIds
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    public function withoutPlugins(array $pluginIds): static
    {
        if ($this->recipe->origin()['kind'] === PanelRecipe::PLUGIN) {
            throw $this->invalid('withoutPlugins() belongs to the panel provider and configure callbacks: a plugin cannot detach another plugin');
        }

        $ids = [];

        foreach (self::input($pluginIds) as $id) {
            if (! is_string($id) || $id === '') {
                throw $this->invalid('withoutPlugins() expects plugin ids, got '.self::describe($id));
            }

            $ids[] = $id;
        }

        return $this->record(PanelRecipe::WITHOUT_PLUGINS, $ids);
    }

    /**
     * @throws RegistryFrozenException
     */
    private function record(string $setting, mixed $value): static
    {
        $this->recipe->record($setting, $value);

        return $this;
    }

    /**
     * @throws DefinitionException
     */
    private function definition(mixed $definition): Source|string
    {
        if ($definition instanceof Source) {
            return $definition;
        }

        if (! is_string($definition) || $definition === '') {
            throw $this->invalid(
                'permissions() expects string-backed enum classes, source objects or names of registered sources, got '.self::describe($definition),
            );
        }

        $name = ltrim($definition, '\\');

        if (enum_exists($name)) {
            if (new ReflectionEnum($name)->getBackingType()?->getName() !== 'string') {
                throw $this->invalid('permissions() expects a string-backed enum, '.$name.' is not one');
            }

            return $name;
        }

        if (str_contains($name, '\\') || class_exists($name) || interface_exists($name) || trait_exists($name)) {
            throw $this->invalid(
                'permissions() got the class name '.$name.', which is not a string-backed enum; a source is attached as an object or by its registered name',
            );
        }

        return $name;
    }

    /**
     * @param  array<mixed>  $hooks
     *
     * @throws DefinitionException
     * @throws RegistryFrozenException
     */
    private function hooks(string $setting, string $method, array $hooks): static
    {
        foreach ($hooks as $hook) {
            if (! is_object($hook) && (! is_string($hook) || $hook === '')) {
                throw $this->invalid($method.'() expects class names, objects or closures, got '.self::describe($hook));
            }
        }

        return $this->record($setting, array_values($hooks));
    }

    /**
     * @param  class-string  $contract
     *
     * @throws DefinitionException
     */
    private function resolver(string $method, mixed $resolver, string $contract): object|string
    {
        if ($resolver instanceof $contract) {
            return $resolver;
        }

        if (is_string($resolver) && is_subclass_of($resolver, $contract)) {
            return ltrim($resolver, '\\');
        }

        throw $this->invalid($method.'() expects objects or classes that implement '.$contract.', got '.self::describe($resolver));
    }

    /**
     * @return SubjectResolver|class-string<SubjectResolver>
     *
     * @throws DefinitionException
     */
    private function subjectResolverValue(mixed $resolver): SubjectResolver|string
    {
        if ($resolver instanceof SubjectResolver) {
            return $resolver;
        }

        if (is_string($resolver)) {
            $normalized = ltrim($resolver, '\\');

            if (is_a($normalized, SubjectResolver::class, true)) {
                return $normalized;
            }
        }

        throw $this->invalid('subjectResolver() expects objects or classes that implement '.SubjectResolver::class.', got '.self::describe($resolver));
    }

    /**
     * Arguments are validated as they arrive: the documented type is a promise of the caller, not a fact.
     *
     * @param  array<mixed>  $input
     * @return array<mixed>
     */
    private static function input(array $input): array
    {
        return $input;
    }

    private function invalid(string $problem): DefinitionException
    {
        return new DefinitionException('Panel "'.$this->recipe->panelId().'": '.$problem.'.');
    }

    private static function describe(mixed $value): string
    {
        return is_string($value) ? '"'.$value.'"' : get_debug_type($value);
    }
}
