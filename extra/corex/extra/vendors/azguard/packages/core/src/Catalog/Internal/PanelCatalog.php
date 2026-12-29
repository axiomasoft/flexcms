<?php

declare(strict_types=1);

namespace AzGuard\Catalog\Internal;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Catalog\PermissionCatalog;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Changes\UnknownPermissionException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\DuplicatePermissionException;
use AzGuard\Exceptions\Definitions\DuplicatePolicyBindingException;
use AzGuard\Exceptions\Definitions\DuplicateRoleException;
use AzGuard\Exceptions\Definitions\InvalidPolicyStructureException;
use AzGuard\Exceptions\Definitions\PrefixConflictException;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Panel;
use AzGuard\Permissions\GrantedToAll;
use AzGuard\Policies\PolicyBinding;
use AzGuard\Roles\BaseRole;
use AzGuard\Roles\GrantedAutomatically;
use AzGuard\Sources\Folder\FolderSource;
use AzGuard\Sources\Internal\PanelSources;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use ReflectionEnum;
use UnitEnum;

/**
 * The catalog of a panel: permissions, code roles and policy bindings contributed by the static sources of the panel.
 *
 * A key is the panel and the local name as the source declared it; neither a plugin nor the panel changes the name.
 * A name contributed twice with equal definitions is one permission owned by the first source; any difference is a
 * collision. Lookups read hash indexes: local name → definition, enum case → local name, first segment → a name.
 *
 * @phpstan-import-type CompiledRole from RoleCompiler
 *
 * @phpstan-type RoleLookup array{exact_map: array<string, true>, wildcards: list<string>, scope_types: array<string, true>, is_automatic: bool}
 * @phpstan-type Owner array{source: string, origin: string}
 * @phpstan-type SourceEntry array{id: string, class: string, origin: string}
 * @phpstan-type DefinitionEntry array{local: string, authority: string, label: ?string, group: ?string, description: ?string, case: array{enum: string, name: string}|null, resource_model: class-string<Model>|null, source: string, origin: string}
 * @phpstan-type BindingEntry array{permission: string|array{enum: string, name: string}, kind: string, policy: class-string|null, method: ?string, ability: ?string, resource_model: class-string<Model>|null}
 * @phpstan-type Snapshot array{panel: string, prefix: ?string, dynamic: bool, sources: list<SourceEntry>, permissions: list<DefinitionEntry>, bindings: array<string, class-string>, binding_methods: array<string, string>, policy_bindings: array<string, BindingEntry>, ability_index: array<class-string<Model>, array<string, ?string>>, roles: array<string, CompiledRole>}
 */
#[Internal]
final class PanelCatalog implements PermissionCatalog
{
    /** @var array<string, PermissionDefinition> static and dynamic definitions by local name */
    private array $definitions = [];

    /** @var array<string, Owner> */
    private array $owners = [];

    /** @var array<string, string> `Enum::Case` => local name */
    private array $enumKeys = [];

    /** @var array<string, string> first segment of a static name => the first static name with it */
    private array $segments = [];

    /** @var array<string, PermissionDefinition> */
    private array $static = [];

    /** @var array<string, class-string> local name => policy class */
    private array $bindings = [];

    /** @var array<string, string> local name => policy method that carries #[Decides] */
    private array $bindingMethods = [];

    /** @var array<string, PolicyBinding> */
    private array $policyBindings = [];

    /** @var array<class-string<Model>, array<string, ?string>> */
    private array $abilityIndex = [];

    /** @var array<string, CompiledRole> */
    private array $roles = [];

    /** @var list<string>|null */
    private ?array $grantedToAll = null;

    /** @var list<class-string<BaseRole>>|null */
    private ?array $automaticRoleClasses = null;

    /** @var array<string, RoleLookup>|null */
    private ?array $roleIndex = null;

    /**
     * @param  list<SourceEntry>  $sources
     */
    private function __construct(
        private readonly string $panel,
        private readonly ?string $prefix,
        private readonly bool $dynamic,
        private readonly array $sources,
    ) {}

    /**
     * Builds the static catalog of a panel; dynamic sources are not read while the application boots.
     *
     * @throws DuplicatePermissionException
     * @throws DuplicateRoleException
     * @throws DuplicatePolicyBindingException
     * @throws InvalidPolicyStructureException
     * @throws InvalidSourceContributionException when a source returns something that is not a definition
     * @throws UnknownPermissionException
     * @throws DefinitionException
     */
    public static function build(Panel $panel, PanelSources $sources, Container $container): self
    {
        $permissionSources = $sources->with(ProvidesPermissions::class);
        $catalog = new self(
            $panel->id(),
            $panel->prefix(),
            array_filter($permissionSources, static fn (array $attached): bool => $attached['source']->isDynamic()) !== [],
            array_map(static fn (array $attached): array => [
                'id' => $attached['source']->id(),
                'class' => $attached['source']::class,
                'origin' => $attached['origin'],
            ], $sources->all()),
        );

        foreach ($permissionSources as ['source' => $source, 'origin' => $origin]) {
            if ($source->isDynamic()) {
                continue;
            }

            foreach (Narrow::iterable($source->permissions($panel)) as $definition) {
                if (! $definition instanceof PermissionDefinition) {
                    throw new InvalidSourceContributionException(
                        'Source "'.$source->id().'" of panel "'.$panel->id().'" returned '.get_debug_type($definition)
                        .' from permissions(); a source returns '.PermissionDefinition::class.' objects.',
                    );
                }

                $catalog->add($definition, ['source' => $source->id(), 'origin' => $origin]);
            }

            if ($source instanceof FolderSource) {
                $catalog->grantedToAll = $source->collectedGrantedToAll();
            }
        }

        $catalog->static = $catalog->definitions;
        $catalog->buildAbilityIndex();

        foreach (new PolicyBindingCompiler($container)->compile($panel, $catalog, $sources) as $local => $binding) {
            $catalog->rememberBinding($local, $binding);
        }

        $catalog->roles = new RoleCompiler($container)->compile($panel, $catalog, $sources);

        return $catalog;
    }

    /**
     * Restores a catalog from its snapshot; null when the snapshot does not describe a valid catalog.
     *
     * @param  array<mixed>  $snapshot
     */
    public static function fromSnapshot(array $snapshot): ?self
    {
        return CatalogSnapshotCodec::decode($snapshot);
    }

    /**
     * Hydrates a PanelCatalog from decoded snapshot parts produced by {@see CatalogSnapshotCodec}.
     *
     * @param  list<SourceEntry>  $sources
     * @param  list<array{definition: PermissionDefinition, owner: Owner}>  $permissions
     * @param  array<string, PolicyBinding>  $policyBindings
     * @param  array<string, CompiledRole>  $roles
     */
    public static function fromDecodedSnapshot(
        string $panel,
        ?string $prefix,
        bool $dynamic,
        array $sources,
        array $permissions,
        array $policyBindings,
        array $roles,
    ): self {
        $catalog = new self($panel, $prefix, $dynamic, $sources);

        foreach ($permissions as ['definition' => $definition, 'owner' => $owner]) {
            $catalog->add($definition, $owner);
        }

        $catalog->static = $catalog->definitions;

        foreach ($policyBindings as $local => $binding) {
            $catalog->rememberBinding($local, $binding);
        }

        $catalog->buildAbilityIndex();
        $catalog->roles = $roles;

        return $catalog;
    }

    public function panel(): string
    {
        return $this->panel;
    }

    public function prefix(): ?string
    {
        return $this->prefix;
    }

    /** @return list<SourceEntry> */
    public function sources(): array
    {
        return $this->sources;
    }

    /** @return array<string, PermissionDefinition> */
    public function staticDefinitions(): array
    {
        return $this->static;
    }

    /** @return array<string, Owner> */
    public function owners(): array
    {
        return $this->owners;
    }

    /** @return array<string, string> */
    public function bindingMethods(): array
    {
        return $this->bindingMethods;
    }

    /** @return array<class-string<Model>, array<string, ?string>> */
    public function abilityIndex(): array
    {
        return $this->abilityIndex;
    }

    public function has(PermissionKey|string $permission): bool
    {
        return $this->local($permission) !== null;
    }

    public function find(PermissionKey|string $permission): ?PermissionDefinition
    {
        $local = $this->local($permission);

        return $local === null ? null : $this->definitions[$local];
    }

    public function get(PermissionKey|string $permission): PermissionDefinition
    {
        return $this->find($permission) ?? throw new UnknownPermissionException(
            'Permission "'.($permission instanceof PermissionKey ? $permission->full() : $permission).'" is not in the catalog of panel "'
            .$this->panel.'".',
        );
    }

    public function keyOf(UnitEnum $case): PermissionKey
    {
        $local = $this->enumKeys[$case::class.'::'.$case->name] ?? throw new UnknownPermissionException(
            'Enum case '.$case::class.'::'.$case->name.' names no permission of panel "'.$this->panel.'".',
        );

        return PermissionKey::of($this->panel, $local);
    }

    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * Whether a static name of the catalog starts with the segment; the name when it does.
     */
    public function nameWithFirstSegment(string $segment): ?string
    {
        return $this->segments[$segment] ?? null;
    }

    /**
     * Whether a source of the panel contributes permissions while the application runs.
     */
    public function isDynamic(): bool
    {
        return $this->dynamic;
    }

    /**
     * @return array<string, class-string> policy class by local name
     */
    public function bindings(): array
    {
        return $this->bindings;
    }

    /**
     * The attributed policy method bound to a local permission name.
     */
    public function bindingMethod(string $permission): ?string
    {
        if (($this->policyBindings[$permission]->kind ?? null) === 'gate') {
            throw new DefinitionException('Native gate bindings have no attributed PHP method.');
        }

        return $this->bindingMethods[$permission] ?? null;
    }

    /** @return array<string, PolicyBinding> */
    public function policyBindings(): array
    {
        return $this->policyBindings;
    }

    public function permissionForAbility(string $model, string $ability): ?string
    {
        return $this->abilityIndex[$model][Str::snake($ability)] ?? null;
    }

    public function abilityIsAmbiguous(string $model, string $ability): bool
    {
        $word = Str::snake($ability);

        return array_key_exists($word, $this->abilityIndex[$model] ?? []) && $this->abilityIndex[$model][$word] === null;
    }

    /**
     * @return array<string, CompiledRole> compiled code roles by role key
     */
    public function roles(): array
    {
        return $this->roles;
    }

    /**
     * Local names of folder permissions declared with `#[GrantedToAll]`.
     *
     * @return list<string>
     */
    public function grantedToAll(): array
    {
        if ($this->grantedToAll !== null) {
            return $this->grantedToAll;
        }

        $enums = [];

        foreach ($this->static as $local => $definition) {
            if ($definition->case === null || ($this->owners[$local]['source'] ?? null) !== 'folder') {
                continue;
            }

            $enums[$definition->case::class][$definition->case->name] = $local;
        }

        $granted = [];

        foreach ($enums as $enumClass => $cases) {
            $reflection = new ReflectionEnum($enumClass);

            foreach ($cases as $caseName => $local) {
                if ($reflection->getCase($caseName)->getAttributes(GrantedToAll::class) !== []) {
                    $granted[] = $local;
                }
            }
        }

        return $this->grantedToAll = $granted;
    }

    /**
     * Compiled role classes that implement {@see GrantedAutomatically}.
     *
     * @return list<class-string<BaseRole>>
     */
    public function automaticRoleClasses(): array
    {
        if ($this->automaticRoleClasses !== null) {
            return $this->automaticRoleClasses;
        }

        $classes = [];

        foreach ($this->roles as $role) {
            $class = $role['class'];

            if (is_subclass_of($class, GrantedAutomatically::class)) {
                $classes[$class] = $class;
            }
        }

        return $this->automaticRoleClasses = array_values($classes);
    }

    public function hasAutomaticRoles(): bool
    {
        return $this->automaticRoleClasses() !== [];
    }

    /**
     * Lazy-built runtime lookup index for compiled code roles by role key.
     *
     * @return array<string, RoleLookup>
     */
    public function roleIndex(): array
    {
        if ($this->roleIndex !== null) {
            return $this->roleIndex;
        }

        $index = [];

        foreach ($this->roles as $key => $role) {
            $exactMap = [];
            $wildcards = [];

            foreach ($role['permissions'] as $pattern) {
                if (str_ends_with($pattern, '*')) {
                    $wildcards[] = $pattern;
                } else {
                    $exactMap[$pattern] = true;
                }
            }

            $scopeTypes = [];

            foreach ($role['scopes'] as $scope) {
                $scopeTypes[$scope['type']] = true;
            }

            $index[$key] = [
                'exact_map' => $exactMap,
                'wildcards' => $wildcards,
                'scope_types' => $scopeTypes,
                'is_automatic' => is_subclass_of($role['class'], GrantedAutomatically::class),
            ];
        }

        return $this->roleIndex = $index;
    }

    /**
     * The catalog with the dynamic permissions of one tenant over its static part; the catalog itself is unchanged.
     *
     * @param  iterable<mixed>  $definitions  permission definitions from dynamic sources; anything else is rejected
     *
     * @throws InvalidSourceContributionException when an item is not a permission definition decided by grants
     * @throws DuplicatePermissionException when a dynamic name repeats a static one
     * @throws PrefixConflictException when a dynamic name starts with the panel prefix
     */
    public function withDynamic(iterable $definitions): self
    {
        $catalog = clone $this;
        $catalog->definitions = $this->static;
        $catalog->owners = array_intersect_key($this->owners, $this->static);
        $segments = [];
        foreach (array_keys($this->static) as $local) {
            $segments[explode('.', $local, 2)[0]] ??= $local;
        }
        $catalog->enumKeys = array_filter(
            $this->enumKeys,
            fn (string $local): bool => isset($this->static[$local]),
        );

        foreach (Narrow::iterable($definitions) as $definition) {
            if (! $definition instanceof PermissionDefinition || $definition->authority !== PermissionAuthority::Grants) {
                throw new InvalidSourceContributionException(
                    'Panel "'.$this->panel.'": a dynamic permission is always decided by grants, got '
                    .($definition instanceof PermissionDefinition ? 'the authority "'.$definition->authority->value.'" for "'.$definition->local.'"' : get_debug_type($definition))
                    .'.',
                );
            }

            if (isset($this->static[$definition->local])) {
                throw new DuplicatePermissionException(
                    'Dynamic permission "'.$definition->local.'" of panel "'.$this->panel.'" repeats a static permission of source "'
                    .$this->owners[$definition->local]['source'].'": static names are reserved in every tenant.',
                );
            }

            if ($this->prefix !== null && explode('.', $definition->local, 2)[0] === $this->prefix) {
                throw new PrefixConflictException(
                    'Dynamic permission "'.$definition->local.'" of panel "'.$this->panel.'" starts with the panel prefix "'
                    .$this->prefix.'": the name would read as a prefixed one.',
                );
            }

            $catalog->add($definition, ['source' => 'dynamic', 'origin' => 'dynamic']);
        }

        $catalog->segments = $segments;

        return $catalog;
    }

    /**
     * Scalars only: no object, closure or service, so the snapshot can be written as a PHP array.
     *
     * @return Snapshot
     */
    public function snapshot(): array
    {
        return CatalogSnapshotCodec::encode($this);
    }

    public function assertExternalAbility(PolicyBinding $binding): void
    {
        foreach ($this->static as $local => $definition) {
            if ($binding->ability === $local || $binding->ability === PermissionKey::of($this->panel, $local)->full()
                || ($this->prefix !== null && $binding->ability === $this->prefix.'.'.$local)) {
                throw new DefinitionException('Native gate mapping cannot target an AzGuard-owned ability.');
            }
        }
    }

    private function buildAbilityIndex(): void
    {
        $this->abilityIndex = [];
        foreach ($this->static as $local => $definition) {
            if ($definition->resourceModel === null) {
                continue;
            }
            $parts = explode('.', $local);
            $word = Str::snake(end($parts));
            $model = $definition->resourceModel;
            $this->abilityIndex[$model][$word] = array_key_exists($word, $this->abilityIndex[$model] ?? []) ? null : $local;
        }
    }

    /**
     * @param  Owner  $owner
     *
     * @throws DuplicatePermissionException
     */
    private function add(PermissionDefinition $definition, array $owner): void
    {
        $local = $definition->local;
        $existing = $this->definitions[$local] ?? null;

        if ($existing !== null && $this->owners[$local]['origin'] !== $owner['origin']) {
            throw new DuplicatePermissionException(
                'Permission "'.$local.'" of panel "'.$this->panel.'" is contributed by '.self::owner($this->owners[$local]).' and '
                .self::owner($owner).': independent origins cannot share a permission name; rename one of them.',
            );
        }

        if ($existing !== null && ! $existing->equals($definition)) {
            throw new DuplicatePermissionException(
                'Permission "'.$local.'" of panel "'.$this->panel.'" is defined differently by '.self::owner($this->owners[$local]).' and '
                .self::owner($owner).': one permission has one definition; rename one of them.',
            );
        }

        if ($definition->case !== null) {
            $enumKey = $definition->case::class.'::'.$definition->case->name;
            $named = $this->enumKeys[$enumKey] ?? null;

            if ($named !== null && $named !== $local) {
                throw new DuplicatePermissionException(
                    'Enum case '.$enumKey.' of panel "'.$this->panel.'" names "'.$named.'" in '.self::owner($this->owners[$named])
                    .' and "'.$local.'" in '.self::owner($owner).': a case names one permission of a panel.',
                );
            }

            $this->enumKeys[$enumKey] = $local;
        }

        if ($existing !== null) {
            return;
        }

        $this->definitions[$local] = $definition;
        $this->owners[$local] = $owner;
        $this->segments[explode('.', $local, 2)[0]] ??= $local;
    }

    private function rememberBinding(string $local, PolicyBinding $binding): void
    {
        $this->policyBindings[$local] = $binding;

        if ($binding->kind === 'php' && $binding->policy !== null && $binding->method !== null) {
            $this->bindings[$local] = $binding->policy;
            $this->bindingMethods[$local] = $binding->method;
        }
    }

    /**
     * The local name of a permission of the catalog, or null.
     */
    private function local(PermissionKey|string $permission): ?string
    {
        if ($permission instanceof PermissionKey) {
            if ($permission->panel() !== $this->panel) {
                return null;
            }

            $permission = $permission->local();
        }

        return isset($this->definitions[$permission]) ? $permission : null;
    }

    /**
     * @param  Owner  $owner
     */
    private static function owner(array $owner): string
    {
        return 'source "'.$owner['source'].'"'.($owner['origin'] === 'provider' ? '' : ' ('.$owner['origin'].')');
    }
}
