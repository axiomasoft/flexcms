<?php

declare(strict_types=1);

namespace AzGuard\Sources\Folder;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\ChecksHealth;
use AzGuard\Contracts\Sources\DescribesSchema;
use AzGuard\Contracts\Sources\EvaluatesAutomaticRoles;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesPolicies;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\ProvidesRoles;
use AzGuard\Contracts\Sources\SourceDescription;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Diagnostics\Internal\Checks\DiscoveryCached;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\DuplicatePermissionException;
use AzGuard\Exceptions\Definitions\DuplicatePolicyBindingException;
use AzGuard\Exceptions\Definitions\InvalidPolicyStructureException;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Internal\PanelRecipe;
use AzGuard\Panels\Panel;
use AzGuard\Policies\Internal\PolicyAttributeReader;
use AzGuard\Policies\PolicyBinding;
use AzGuard\Roles\BaseRole;
use AzGuard\Roles\GrantedAutomatically;
use AzGuard\Roles\SelectsAutomaticRoleScopes;
use AzGuard\Sources\Folder\Internal\AttributeReader;
use AzGuard\Sources\Folder\Internal\DiscoverySnapshot;
use AzGuard\Sources\Folder\Internal\PanelDiscovery;
use AzGuard\Sources\Internal\PanelSources;
use BackedEnum;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use UnitEnum;

/**
 * The folder of a panel: permission enums, policies, roles and scopes found next to the provider.
 *
 * Every panel has this source first. One `FolderSource` in `permissions([...])` configures that
 * built-in source; a second one is rejected. Names contributed by a plugin are stored as declared.
 */
#[Api(since: '1.0')]
final class FolderSource implements ChecksHealth, DescribesSchema, EvaluatesAutomaticRoles, FiltersQueries, ProvidesGrants, ProvidesPermissions, ProvidesPolicies, ProvidesRoleGrants, ProvidesRoles
{
    /** @var array{permissions: ?string, policies: ?string, roles: ?string, abilities: ?string} */
    private array $folders = [
        'permissions' => null,
        'policies' => null,
        'roles' => null,
        'abilities' => null,
    ];

    private ?DiscoverySnapshot $discovery = null;

    private ?PanelRecipe $recipe = null;

    private ?Container $container = null;

    /** @var list<class-string<BaseRole>>|null */
    private ?array $roleClasses = null;

    /** @var list<class-string<BaseRole>>|null */
    private ?array $automaticRoleClasses = null;

    /** @var list<string>|null */
    private ?array $compiledGrantedToAll = null;

    /** @var list<string>|null */
    private ?array $collectedGrantedToAll = null;

    /** @var list<string>|null */
    private ?array $enumGrantedToAll = null;

    public static function make(): static
    {
        return new self;
    }

    /**
     * Replaces the configured names of the permission, policy, role and ability folders.
     *
     * Names left null keep the `discovery` section of the configuration. `permissions` and `policies`
     * must stay different directories.
     *
     * @throws InvalidConfigurationException when any folder name contains traversal, wildcards, backslashes or invalid segments
     */
    public function folders(
        ?string $permissions = null,
        ?string $policies = null,
        ?string $roles = null,
        ?string $abilities = null,
    ): static {
        $copy = clone $this;
        $copy->folders = [
            'permissions' => $permissions === null ? null : PanelDiscovery::validateFolder('permissions', $permissions),
            'policies' => $policies === null ? null : PanelDiscovery::validateFolder('policies', $policies),
            'roles' => $roles === null ? null : PanelDiscovery::validateFolder('roles', $roles),
            'abilities' => $abilities === null ? null : PanelDiscovery::validateFolder('abilities', $abilities),
        ];

        return $copy;
    }

    /**
     * @return array{permissions: ?string, policies: ?string, roles: ?string, abilities: ?string}
     */
    public function folderNames(): array
    {
        return $this->folders;
    }

    public function id(): string
    {
        return 'folder';
    }

    public function isDynamic(): bool
    {
        return false;
    }

    /** Whether the catalog cache still records what discovery finds in the folders. */
    public function doctorChecks(): array
    {
        $check = $this->container !== null
            ? $this->container->make(DiscoveryCached::class)
            : app(DiscoveryCached::class);

        return [Narrow::instance($check, DiscoveryCached::class, 'DiscoveryCached check')];
    }

    /**
     * The one folder source written into the recipe, with the layer that wrote it.
     *
     * @return array{source: self, origin: string, plugin: ?string}|null
     *
     * @throws DefinitionException when the recipe names more than one folder source
     */
    #[Internal('compiler wiring')]
    public static function configured(object $recipe): ?array
    {
        if (! $recipe instanceof PanelRecipe) {
            throw new InvalidArgumentException('FolderSource requires an internal PanelRecipe instance.');
        }

        $found = null;

        foreach ($recipe->layered(PanelRecipe::PERMISSIONS) as $record) {
            foreach (is_array($record['value']) ? $record['value'] : [] as $definition) {
                if (! $definition instanceof self) {
                    continue;
                }

                if ($found !== null) {
                    throw new DefinitionException(
                        'Panel "'.$recipe->panelId().'" names more than one folder source: permissions([...]) configures the built-in '
                        .'folder source once.',
                    );
                }

                $origin = $record['origin'];
                $found = [
                    'source' => $definition,
                    'origin' => $origin['kind'] === PanelRecipe::PLUGIN ? PanelRecipe::PLUGIN.':'.$origin['plugin'] : $origin['kind'],
                    'plugin' => $origin['plugin'],
                ];
            }
        }

        return $found;
    }

    #[Internal('compiler wiring')]
    public function bind(object $discovery, object $recipe, Container $container): void
    {
        if (! $discovery instanceof DiscoverySnapshot || ! $recipe instanceof PanelRecipe) {
            throw new InvalidArgumentException('FolderSource binding requires internal discovery and recipe instances.');
        }
        $this->discovery = $discovery;
        $this->recipe = $recipe;
        $this->container = $container;
        $this->automaticRoleClasses = null;
        $this->compiledGrantedToAll = null;
        $this->collectedGrantedToAll = null;
        $this->enumGrantedToAll = null;
    }

    /**
     * The compiled panel roles, including roles declared by other sources, bound when the sources are prepared for a
     * compiled catalog (`PanelSources::of()`).
     *
     * @param  list<class-string<BaseRole>>  $classes
     */
    public function bindRoleClasses(array $classes): void
    {
        $this->roleClasses = $classes;
        $this->automaticRoleClasses = null;
    }

    /**
     * Binds precomputed granted-to-all permission names and automatic role classes from the compiled catalog.
     *
     * @param  list<string>  $grantedToAll
     * @param  list<class-string<BaseRole>>  $automaticRoleClasses
     */
    #[Internal('compiler wiring')]
    public function bindCompiled(array $grantedToAll, array $automaticRoleClasses): void
    {
        $this->compiledGrantedToAll = $grantedToAll;
        $this->automaticRoleClasses = $automaticRoleClasses;
    }

    /**
     * Returns the granted-to-all permission local names collected during `permissions()`, if already collected.
     *
     * @return list<string>|null
     */
    #[Internal('compiler wiring')]
    public function collectedGrantedToAll(): ?array
    {
        return $this->collectedGrantedToAll;
    }

    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        $discovery = $this->prepared($panel);
        $definitions = [];
        $known = [];
        $granted = [];

        foreach ($discovery->definitions as $row) {
            $this->validateAutomaticGrant($row);
            $known[$row['case']['enum']] = true;

            if ($row['granted_to_all']) {
                $granted[] = $row['local'];
            }
            $this->remember($definitions, AttributeReader::definition($row), $panel);
        }

        foreach ($this->recipe()->enums() as $enum) {
            if (isset($known[$enum]) || ! is_subclass_of($enum, BackedEnum::class)) {
                continue;
            }

            foreach (AttributeReader::rows($enum, null) as $row) {
                $this->validateAutomaticGrant($row);

                if ($row['granted_to_all']) {
                    $granted[] = $row['local'];
                }
                $this->remember($definitions, AttributeReader::definition($row), $panel);
            }
        }

        $this->collectedGrantedToAll = array_values(array_unique($granted));

        return $definitions;
    }

    public function roles(Panel $panel): iterable
    {
        $this->prepared($panel);
        $roles = [];

        foreach ([...$this->discovery()->roles, ...$this->recipe()->roles()] as $class) {
            if (isset($roles[$class])) {
                continue;
            }

            $role = $this->container()->make($class);
            $roles[$class] = $role instanceof BaseRole ? $role : throw new DefinitionException(
                'Panel "'.$panel->id().'" found the role '.$class.', and the container returned '.get_debug_type($role).'.',
            );
        }

        return array_values($roles);
    }

    public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $automaticRoles = $this->automaticRoles();

        if ($automaticRoles === []) {
            return;
        }

        $model = $context->subjectModel();
        $panel = $context->panel();

        if ($model === null || ! $panel->accepts($subject) || ! $panel->accepts($model)) {
            return;
        }

        foreach ($automaticRoles as $class) {
            $role = $this->container()->make($class);

            if (! $role instanceof BaseRole) {
                throw new DefinitionException('The automatic role '.$class.' resolved '.get_debug_type($role).'.');
            }

            if (! $role instanceof GrantedAutomatically) {
                throw new DefinitionException('The automatic role '.$class.' does not implement '.GrantedAutomatically::class.'.');
            }

            foreach ($scopes as $scope) {
                if ($role->appliesTo($model, $scope)) {
                    yield RoleContribution::of(RoleKey::of($panel->id(), $role->key()), $scope, 'folder', origin: 'automatic');
                }
            }
        }
    }

    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $panel = $context->panel();

        if ($context->subjectModel() === null || ! $panel->accepts($subject)) {
            return;
        }

        $permissions = $this->compiledGrantedToAll;

        if ($permissions === null) {
            $discovery = $this->prepared($panel);
            $permissions = array_values(array_unique([...$discovery->grantedToAll, ...$this->enumGrantedToAll()]));
        }

        if ($permissions === []) {
            return;
        }

        foreach ($permissions as $permission) {
            foreach ($scopes as $scope) {
                yield Grant::of(PermissionPattern::of($panel->id(), $permission), 'folder', $scope, origin: 'granted_to_all');
            }
        }
    }

    public function volatility(): Volatility
    {
        return Volatility::Request;
    }

    public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): ?AssignmentScopeSelection
    {
        if ($this->automaticRoles() !== []) {
            return null;
        }
        $items = [];
        foreach ($this->grants($subject, [AccessScope::in($context->scope()->tenant)], $context) as $grant) {
            $items[] = $grant;
        }

        return $items === [] ? AssignmentScopeSelection::nowhere() : AssignmentScopeSelection::inEveryContext($items);
    }

    /**
     * @return list<AssignmentScopeSelection>|null
     */
    #[Internal('Separate selections retain the distinct every-context semantics of granted-to-all permissions.')]
    public function exactSelections(SubjectRef $subject, ?string $contextType, EvaluationContext $context): ?array
    {
        $items = iterator_to_array($this->grants($subject, [AccessScope::in($context->scope()->tenant)], $context), false);
        $selections = [$items === [] ? AssignmentScopeSelection::nowhere() : AssignmentScopeSelection::inEveryContext($items)];
        $automaticRoles = $this->automaticRoles();

        if ($automaticRoles === []) {
            return $selections;
        }

        $model = $context->subjectModel();
        $total = 0;
        foreach ($automaticRoles as $class) {
            if (! is_subclass_of($class, SelectsAutomaticRoleScopes::class)) {
                return null;
            }

            if ($model === null || ! $context->panel()->accepts($subject) || ! $context->panel()->accepts($model)) {
                continue;
            }
            $role = $this->container()->make($class);

            if (! $role instanceof BaseRole || ! $role instanceof GrantedAutomatically || ! $role instanceof SelectsAutomaticRoleScopes) {
                throw new DefinitionException('Automatic role resolver returned an incompatible role.');
            }
            $scopes = $role->exactAutomaticScopes($model, $contextType, $context);

            if ($scopes === null) {
                return null;
            }
            $total += count($scopes);

            if ($total > 1000) {
                throw new VisibilityNotSupportedException('selection_budget', self::class);
            }
            $items = $refs = [];
            $global = false;
            $index = 0;
            foreach (Narrow::iterable($scopes) as $key => $scope) {
                if ($key !== $index++ || ! $scope instanceof AccessScope
                    || (! $scope->tenant->equals($context->scope()->tenant) && ! $scope->tenant->isGlobal())
                    || (! $scope->context->isGlobal() && ($contextType === null || $scope->context->type() !== $contextType))) {
                    throw new InvalidSourceContributionException('Invalid automatic role scope.');
                }
                $items[] = RoleContribution::of(RoleKey::of($context->panel()->id(), $role->key()), $scope, $this->id(), origin: 'automatic');

                if ($scope->context->isGlobal()) {
                    $global = true;
                } else {
                    $refs[] = $scope->context;
                }
            }
            $selections[] = $global ? AssignmentScopeSelection::everywhere($items) : AssignmentScopeSelection::in($refs, $items);
        }

        return $selections;
    }

    /**
     * The `#[GrantedToAll]` permissions of the enums of the recipe. Code does not change within a process, so they are
     * read by reflection once per source instead of once per check; a definition error is not memoized and is thrown
     * again on the next read.
     *
     * @return list<string>
     *
     * @throws DefinitionException
     */
    private function enumGrantedToAll(): array
    {
        if ($this->enumGrantedToAll !== null) {
            return $this->enumGrantedToAll;
        }
        $permissions = [];
        foreach ($this->recipe()->enums() as $enum) {
            if (! is_subclass_of($enum, BackedEnum::class)) {
                continue;
            }

            foreach (AttributeReader::rows($enum, null) as $row) {
                $this->validateAutomaticGrant($row);

                if ($row['granted_to_all']) {
                    $permissions[] = $row['local'];
                }
            }
        }

        return $this->enumGrantedToAll = $permissions;
    }

    /** @param array{local: string, authority: string, granted_to_all: bool} $row */
    private function validateAutomaticGrant(array $row): void
    {
        if ($row['granted_to_all'] && $row['authority'] !== PermissionAuthority::Grants->value) {
            throw new DefinitionException('Permission "'.$row['local'].'" declares #[GrantedToAll] in PolicyOnly mode.');
        }
    }

    public function policies(Panel $panel): iterable
    {
        $discovery = $this->prepared($panel);
        $bindings = [];
        $seen = [];

        foreach ($discovery->bindings as $row) {
            $binding = $this->binding($row, $panel);
            $bindings[] = $binding;
            $seen[$this->local($binding, $panel)] = $binding;
        }

        foreach ($this->recipe()->items(PanelRecipe::POLICIES) as $declared) {
            foreach ($this->declared($declared, $panel) as $binding) {
                $local = $this->local($binding, $panel);
                $owner = $seen[$local] ?? null;

                if ($owner !== null) {
                    throw new DuplicatePolicyBindingException(
                        'Permission "'.$local.'" of panel "'.$panel->id().'" is already bound to '.($owner->policy ?? $owner->ability)
                        .' and policies() binds it to '.($binding->policy ?? $binding->ability).': a permission has one policy.',
                    );
                }

                $seen[$local] = $binding;
                $bindings[] = $binding;
            }
        }

        return $bindings;
    }

    public function describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription
    {
        return new SourceDescription($this->id(), self::class, PanelSources::capabilities($this), false, label: 'Folder');
    }

    /**
     * @param  list<PermissionDefinition>  $definitions
     *
     * @throws DuplicatePermissionException
     */
    private function remember(array &$definitions, PermissionDefinition $definition, Panel $panel): void
    {
        foreach ($definitions as $existing) {
            if ($existing->local !== $definition->local && $existing->case !== $definition->case) {
                continue;
            }

            if ($existing->equals($definition)) {
                return;
            }

            throw new DuplicatePermissionException(
                'Permission "'.$definition->local.'" of panel "'.$panel->id().'" is declared more than once in the panel folders: '
                .'one permission has one definition.',
            );
        }

        $definitions[] = $definition;
    }

    /**
     * @param  array{permission: string|array{enum: string, name: string}, policy: class-string, method: string, roots: list<string>}  $row
     */
    private function binding(array $row, Panel $panel): PolicyBinding
    {
        $permission = $row['permission'];

        if (is_array($permission)) {
            $case = constant($permission['enum'].'::'.$permission['name']);
            $permission = $case instanceof UnitEnum ? $case : throw new DefinitionException(
                'Panel "'.$panel->id().'" cached '.$permission['enum'].'::'.$permission['name'].', which is not an enum case.',
            );
        }

        return PolicyBinding::for($permission, $row['policy'], $row['method']);
    }

    /**
     * @return list<PolicyBinding>
     *
     * @throws DefinitionException
     * @throws InvalidPolicyStructureException
     */
    private function declared(mixed $declared, Panel $panel): array
    {
        if ($declared instanceof PolicyBinding) {
            return [$declared];
        }

        if (! is_string($declared) || ! class_exists($declared)) {
            throw new DefinitionException(
                'Panel "'.$panel->id().'": policies() expects policy classes or '.PolicyBinding::class.' objects, got '.get_debug_type($declared).'.',
            );
        }

        $enum = PolicyAttributeReader::policyFor($declared, $panel->id());
        $bindings = [];

        foreach (PolicyAttributeReader::decides($declared, ownOnly: true) as ['method' => $methodName, 'permission' => $permission]) {
            $this->accepts($permission, $enum, $declared, $methodName, $panel);
            $bindings[] = PolicyBinding::for($permission, $declared, $methodName);
        }

        return $bindings;
    }

    /**
     * @param  class-string<BackedEnum>|null  $enum
     *
     * @throws InvalidPolicyStructureException
     */
    private function accepts(UnitEnum|string $permission, ?string $enum, string $class, string $method, Panel $panel): void
    {
        if ($permission instanceof UnitEnum) {
            if ($enum !== null && $permission::class !== $enum) {
                throw new InvalidPolicyStructureException(
                    'Panel "'.$panel->id().'": '.$class.'::'.$method.' decides '.$permission::class.'::'.$permission->name
                    .', which is outside '.$enum.'.',
                );
            }

            return;
        }

        if ($enum === null) {
            return;
        }

        if (PolicyAttributeReader::enumCaseName($enum, $permission) !== null) {
            return;
        }

        throw new InvalidPolicyStructureException(
            'Panel "'.$panel->id().'": '.$class.'::'.$method.' decides '.json_encode($permission).', which is not a case of '.$enum.'.',
        );
    }

    private function local(PolicyBinding $binding, Panel $panel): string
    {
        $permission = $binding->permission;

        if ($permission instanceof BackedEnum && is_string($permission->value)) {
            return $permission->value;
        }

        if (is_string($permission)) {
            return $permission;
        }

        throw new DefinitionException('Panel "'.$panel->id().'" has a policy binding whose permission is not a local name.');
    }

    private function prepared(Panel $panel): DiscoverySnapshot
    {
        return $this->discovery ?? throw new DefinitionException(
            'The folder source of panel "'.$panel->id().'" was read before the panel was compiled.',
        );
    }

    private function discovery(): DiscoverySnapshot
    {
        return $this->discovery ?? throw new DefinitionException('The folder source has no discovery result.');
    }

    private function recipe(): PanelRecipe
    {
        return $this->recipe ?? throw new DefinitionException('The folder source has no panel recipe.');
    }

    /** @return list<class-string<BaseRole>> */
    private function automaticRoles(): array
    {
        if ($this->automaticRoleClasses !== null) {
            return $this->automaticRoleClasses;
        }

        $classes = [];
        foreach ($this->resolvedRoleClasses() as $class) {
            if (is_subclass_of($class, BaseRole::class) && is_subclass_of($class, GrantedAutomatically::class)) {
                $classes[$class] = $class;
            }
        }

        return $this->automaticRoleClasses = array_values($classes);
    }

    /** @return list<class-string> */
    private function resolvedRoleClasses(): array
    {
        return $this->roleClasses ?? [...$this->discovery()->roles, ...$this->recipe()->roles()];
    }

    private function container(): Container
    {
        return $this->container ?? throw new DefinitionException('The folder source has no container.');
    }
}
