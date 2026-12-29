<?php

declare(strict_types=1);

namespace AzGuard\Panels\Internal;

use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Contracts\Authorization\AfterHook;
use AzGuard\Contracts\Authorization\BeforeHook;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Contracts\Changes\ChangeParticipant;
use AzGuard\Contracts\Changes\ChangePipe;
use AzGuard\Contracts\Diagnostics\DoctorCheck;
use AzGuard\Contracts\Scopes\AssignmentScopeResolver;
use AzGuard\Contracts\Scopes\ResourceScopeResolver;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Contracts\Tenancy\TenantResolver;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefaultPanelConflictException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\PrefixConflictException;
use AzGuard\Exceptions\Plugins\PluginConflictException;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use AzGuard\Panels\SubjectDescriptor;
use AzGuard\Schema\Field;
use AzGuard\Schema\FieldTarget;
use AzGuard\Sources\Folder\Internal\DiscoverySnapshot;
use AzGuard\Sources\Internal\PanelSources;
use AzGuard\Tenancy\TenantPolicy;
use BackedEnum;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use ReflectionClass;
use Throwable;
use UnitEnum;

/**
 * Registers the plugins of a panel, turns its sealed recipe into a panel and checks what only the whole set of
 * panels can tell.
 *
 * A scalar setting is taken from the highest layer that sets it: the panel provider (with its `configure(id)`
 * additions), then plugins, then `configure` for all panels, then the `defaults` of the configuration. Inside a
 * layer the last record wins. Two plugins that set one setting to different values are a conflict unless the
 * provider decides. A list keeps the items of every layer; no layer replaces another one.
 */
#[Internal]
final class PanelCompiler
{
    /** Base names of the authority tables only the core writer touches; no participant may declare one. */
    private const array CORE_TABLES = ['permissions', 'role_grants', 'permission_grants', 'panel_state', 'subject_revisions', 'storage_state'];

    private readonly PluginRegistrar $plugins;

    private readonly ScopeDeclarationCompiler $scopes;

    /**
     * @param  (Closure(): array<string, bool|int|string|null>)|null  $defaults  values of the `defaults` section
     *                                                                           of the configuration by setting
     *                                                                           name, read when a panel is compiled
     * @param  (Closure(): array{tenants: list<class-string>, scopes: list<class-string>})|null  $resolvers  tenant and
     *                                                                                                       assignment scope resolvers of the
     *                                                                                                       configuration, tried after those of
     *                                                                                                       the panel
     */
    public function __construct(private readonly ?Closure $defaults = null, private readonly ?Closure $resolvers = null)
    {
        $this->plugins = new PluginRegistrar;
        $this->scopes = new ScopeDeclarationCompiler;
    }

    /**
     * Runs `register()` of every plugin of the panel and seals the recipe.
     *
     * @throws DefinitionException when a plugin cannot be created or its id is malformed
     * @throws PluginConflictException when two plugins of the panel share an id, or a plugin outside the package
     *                                 takes an id of the reserved `azguard/` prefix
     */
    public function register(PanelRecipe $recipe, PanelBuilder $builder, Container $container, string $buildId): void
    {
        $this->plugins->register($recipe, $builder, $container, $buildId);
    }

    /**
     * @throws PluginConflictException
     * @throws InvalidConfigurationException
     */
    public function compile(PanelRecipe $recipe, ?PanelSources $sources = null, ?Container $container = null): Panel
    {
        $id = $recipe->panelId();
        $label = LayerPrecedence::resolved($recipe, PanelRecipe::LABEL)['value'] ?? null;
        $description = LayerPrecedence::resolved($recipe, PanelRecipe::DESCRIPTION)['value'] ?? null;
        $tenants = LayerPrecedence::resolved($recipe, PanelRecipe::TENANTS)['value'] ?? TenantPolicy::none();

        if (! $tenants instanceof TenantPolicy) {
            throw new DefinitionException('Panel '.$id.' requires a tenant policy object.');
        }
        $this->membership($tenants->membership(), $container, 'tenant_scope', 'Tenant');
        $options = $this->options($recipe);
        [$scopes, $definitions] = $this->scopes->compile($recipe, $tenants, $container);

        $subjects = $this->subjects($recipe);
        $subjectResolver = LayerPrecedence::resolved($recipe, PanelRecipe::SUBJECT_RESOLVER)['value'] ?? null;

        if ($subjectResolver !== null && ! $subjectResolver instanceof SubjectResolver && (! is_string($subjectResolver) || ! is_a($subjectResolver, SubjectResolver::class, true))) {
            throw new DefinitionException('Panel '.$id.' requires a subject resolver implementing '.SubjectResolver::class.'.');
        }

        return new Panel(
            id: $id,
            label: is_string($label) ? $label : $id,
            default: (LayerPrecedence::resolved($recipe, PanelRecipe::DEFAULT)['value'] ?? false) === true,
            settings: $this->settings($recipe),
            subjectModels: array_map(static fn (SubjectDescriptor $subject): string => $subject->model, $subjects),
            pluginIds: $recipe->pluginIds(),
            resolved: $sources,
            writable: $sources !== null && $sources->writable(),
            writer: $sources !== null && $container !== null ? $sources->writer($container) : null,
            grantFields: $this->fields($recipe),
            beforeHooks: $this->slot($recipe, PanelRecipe::BEFORE, BeforeHook::class, 'before'),
            afterHooks: $this->slot($recipe, PanelRecipe::AFTER, AfterHook::class, 'after'),
            accessRestrictions: $this->components($recipe, PanelRecipe::RESTRICTIONS, Restriction::class),
            conditions: $this->components($recipe, PanelRecipe::GRANT_CONDITIONS, GrantCondition::class),
            tenantPolicy: $tenants,
            scopeDeclaration: $scopes,
            scopeDefinitions: $definitions,
            tenantResolvers: [...$this->components($recipe, PanelRecipe::TENANT_RESOLVERS, TenantResolver::class), ...$this->configured('tenants', TenantResolver::class)],
            scopeResolvers: [...$this->components($recipe, PanelRecipe::SCOPE_RESOLVERS, AssignmentScopeResolver::class), ...$this->configured('scopes', AssignmentScopeResolver::class)],
            resourceScopes: $this->resourceScopes($recipe),
            changingPipes: $this->slot($recipe, PanelRecipe::CHANGING, ChangePipe::class, 'handle'),
            changeParticipants: $this->participants($recipe, $sources, $container),
            subjectDescriptors: $subjects,
            entryPermission: $this->entry($recipe),
            deniedResponse: $this->deniedResponse($recipe),
            entryMiddleware: array_values(array_filter(self::items($recipe, PanelRecipe::MIDDLEWARE), is_string(...))),
            routeChecks: (LayerPrecedence::resolved($recipe, PanelRecipe::REQUIRE_ROUTE_CHECKS)['value'] ?? false) === true,
            healthChecks: $this->doctorChecks($recipe),
            options: $options,
            subjectResolver: $subjectResolver,
            description: is_string($description) ? $description : null,
            presentationOptions: $this->presentation($recipe),
        );
    }

    /**
     * Module options by class: for one class the provider wins over plugins, plugins over `configure`; two plugins
     * that give different objects of one class are a conflict, as with any other setting.
     *
     * @return array<class-string, object>
     *
     * @throws PluginConflictException
     */
    private function options(PanelRecipe $recipe): array
    {
        $byClass = [];

        foreach ($recipe->layered(PanelRecipe::OPTIONS) as $record) {
            if (is_object($record['value'])) {
                $byClass[$record['value']::class][] = $record;
            }
        }
        $options = [];

        foreach ($byClass as $class => $records) {
            $value = LayerPrecedence::pick($recipe->panelId(), 'options '.$class, $records)['value'];

            if (is_object($value)) {
                $options[$class] = $value;
            }
        }
        ksort($options, SORT_STRING);

        return $options;
    }

    /**
     * Participants of `participants()` as declared, with the tables they declare. Only a panel with the core writer takes
     * participants; a participant may not declare an authority table, and two participants of one panel may not
     * declare the same table. A class name is built here only to read `tables()`; the change pipeline builds it anew
     * for every operation, like every other handler.
     *
     * @return list<array{participant: ChangeParticipant|class-string<ChangeParticipant>, tables: list<string>}>
     *
     * @throws DefinitionException
     */
    private function participants(PanelRecipe $recipe, ?PanelSources $sources, ?Container $container): array
    {
        $panel = $recipe->panelId();
        $participants = $owners = $explicit = [];
        $records = [
            ...array_map(static fn (array $record): array => ['record' => $record, 'optional' => false], $recipe->layered(PanelRecipe::PARTICIPANTS)),
            ...($sources !== null && $sources->writable()
                ? array_map(static fn (array $record): array => ['record' => $record, 'optional' => true], $recipe->layered(PanelRecipe::WRITABLE_PARTICIPANTS))
                : []),
        ];

        foreach ($records as ['record' => $record, 'optional' => $optional]) {
            foreach (is_array($record['value']) ? $record['value'] : [] as $item) {
                $where = 'Panel '.$panel.' participant '.LayerPrecedence::describe($item).' from '.json_encode($record['origin']).': ';

                if ($sources === null || ! $sources->writable()) {
                    throw new DefinitionException($where.'participants need the database writer of the panel.');
                }
                $participant = $this->participant($where, $item, $container);

                if ($optional && (in_array($item, $explicit, true) || in_array($participant::class, $explicit, true))) {
                    continue;
                }
                $tables = [];

                foreach (self::declared($participant->tables()) as $table) {
                    if (! is_string($table) || $table === '') {
                        throw new DefinitionException($where.'tables() lists base names of tables, got '.LayerPrecedence::describe($table).'.');
                    }

                    // One spelling per table: a case-insensitive driver reads `ROLE_GRANTS` as the core table.
                    if (preg_match('/\A[a-z][a-z0-9_]*\z/', $table) !== 1) {
                        throw new DefinitionException($where.'tables() lists base names of tables in lower-case ASCII letters, digits and underscores, got '.LayerPrecedence::describe($table).'.');
                    }

                    if (in_array($table, self::CORE_TABLES, true)) {
                        throw new DefinitionException($where.'the table '.$table.' belongs to the core writer.');
                    }

                    if (isset($owners[$table])) {
                        throw new DefinitionException($where.'the table '.$table.' is already declared by '.$owners[$table].'.');
                    }
                    $owners[$table] = $participant::class;
                    $tables[] = $table;
                }
                $resolved = is_string($item) && is_subclass_of($item, ChangeParticipant::class) ? $item : $participant;
                $participants[] = ['participant' => $resolved, 'tables' => $tables];

                if (! $optional) {
                    $explicit[] = $resolved;
                    $explicit[] = $participant::class;
                }
            }
        }

        return $participants;
    }

    /**
     * The tables as a participant returned them: the documented type is a promise of the implementation, not a fact.
     *
     * @param  array<mixed>  $tables
     * @return array<mixed>
     */
    private static function declared(array $tables): array
    {
        return $tables;
    }

    /** @throws DefinitionException */
    private function participant(string $where, mixed $item, ?Container $container): ChangeParticipant
    {
        if ($item instanceof ChangeParticipant) {
            return $item;
        }

        if (! is_string($item) || ! is_subclass_of($item, ChangeParticipant::class)) {
            throw new DefinitionException($where.'expects '.ChangeParticipant::class.' or its class name.');
        }

        try {
            $participant = $container === null ? new $item : $container->make($item);
        } catch (Throwable $error) {
            throw new DefinitionException($where.'the participant cannot be created: '.$error->getMessage(), previous: $error);
        }

        return $participant instanceof ChangeParticipant ? $participant
            : throw new DefinitionException($where.'the container did not build a '.ChangeParticipant::class.'.');
    }

    /**
     * Doctor checks of `doctorChecks()`: an object or a class that implements `DoctorCheck`, with where it came from.
     *
     * @return list<array{check: DoctorCheck|class-string<DoctorCheck>, origin: string}>
     *
     * @throws DefinitionException
     */
    private function doctorChecks(PanelRecipe $recipe): array
    {
        $checks = [];
        foreach ($recipe->layered(PanelRecipe::DOCTOR_CHECKS) as $record) {
            $origin = $record['origin']['kind'] === PanelRecipe::PLUGIN ? PanelRecipe::PLUGIN.':'.$record['origin']['plugin'] : $record['origin']['kind'];
            foreach (is_array($record['value']) ? $record['value'] : [] as $check) {
                if (! $check instanceof DoctorCheck && (! is_string($check) || ! is_subclass_of($check, DoctorCheck::class))) {
                    throw new DefinitionException('Panel '.$recipe->panelId().' expects a '.DoctorCheck::class.' object or class in doctorChecks from '
                        .json_encode($record['origin']).', got '.LayerPrecedence::describe($check).'.');
                }
                $checks[] = ['check' => $check, 'origin' => $origin];
            }
        }

        return $checks;
    }

    /**
     * @throws PluginConflictException
     */
    private function entry(PanelRecipe $recipe): string|UnitEnum|null
    {
        $entry = LayerPrecedence::resolved($recipe, PanelRecipe::ENTRY)['value'] ?? null;

        return is_string($entry) || $entry instanceof UnitEnum ? $entry : null;
    }

    /**
     * @return (Closure(mixed...): mixed)|string|null
     *
     * @throws PluginConflictException
     */
    private function deniedResponse(PanelRecipe $recipe): Closure|string|null
    {
        $response = LayerPrecedence::resolved($recipe, PanelRecipe::ON_DENIED)['value'] ?? null;

        return is_string($response) || $response instanceof Closure ? $response : null;
    }

    /**
     * One descriptor per model; a guard or directory declared twice with different values is a conflict.
     *
     * @return list<SubjectDescriptor>
     *
     * @throws DefinitionException
     */
    private function subjects(PanelRecipe $recipe): array
    {
        $byModel = [];
        foreach ($recipe->subjects() as $subject) {
            $known = $byModel[$subject['model']] ?? null;

            if ($known === null) {
                $byModel[$subject['model']] = new SubjectDescriptor($subject['model'], $subject['guard'], $subject['directory']);

                continue;
            }
            foreach (['guard', 'directory'] as $setting) {
                if ($subject[$setting] !== null && $known->{$setting} !== null && $subject[$setting] !== $known->{$setting}) {
                    throw new DefinitionException('Panel '.$recipe->panelId().' declares subject '.$subject['model'].' with two '.$setting.'s: '
                        .$known->{$setting}.' and '.$subject[$setting].'.');
                }
            }
            $byModel[$subject['model']] = new SubjectDescriptor($subject['model'], $known->guard ?? $subject['guard'], $known->directory ?? $subject['directory']);
        }

        return array_values($byModel);
    }

    /** @param object|class-string|null $adapter */
    private function membership(object|string|null $adapter, ?Container $container, string $check, string $kind): void
    {
        if (is_string($adapter) && ! ($container?->bound($adapter) ?? false) && ! new ReflectionClass($adapter)->isInstantiable()) {
            throw InvalidConfigurationException::failing($check, $kind.' membership adapter '.$adapter.' has no container binding: bind it or name a class that can be created.');
        }
    }

    /** @return array<class-string<Model>, ResourceScopeResolver|class-string<ResourceScopeResolver>> */
    private function resourceScopes(PanelRecipe $recipe): array
    {
        $compiled = [];
        foreach ($recipe->items(PanelRecipe::RESOURCE_SCOPES) as $item) {
            if (! is_array($item) || ! is_string($item['resource'] ?? null) || ! isset($item['resolver'])) {
                throw new DefinitionException('Panel '.$recipe->panelId().' has an invalid resource scope resolver binding.');
            }
            $resource = $item['resource'];
            $resolver = $item['resolver'];

            if (! is_subclass_of($resource, Model::class) || (! $resolver instanceof ResourceScopeResolver
                && (! is_string($resolver) || ! is_subclass_of($resolver, ResourceScopeResolver::class)))) {
                throw new DefinitionException('Panel '.$recipe->panelId().' requires resource models and authoritative resource scope resolvers.');
            }

            if (isset($compiled[$resource]) && ! LayerPrecedence::sameValue($compiled[$resource], $resolver)) {
                throw new DefinitionException('Panel '.$recipe->panelId().' declares conflicting resource scope resolvers for '.$resource.'.');
            }
            $compiled[$resource] = $resolver;
        }

        return $compiled;
    }

    /**
     * The entries of a hook or pipe slot: an object or a class of the slot's contract, or a closure whose parameters
     * and return type fit the contract method. Anything else fails here, not at the first request.
     *
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @param  non-empty-string  $method  the one method of the contract a closure stands for
     * @return list<T|class-string<T>|Closure(mixed...): mixed>
     *
     * @throws DefinitionException
     */
    private function slot(PanelRecipe $recipe, string $setting, string $contract, string $method): array
    {
        $entries = [];
        foreach ($recipe->layered($setting) as $record) {
            foreach (is_array($record['value']) ? $record['value'] : [] as $item) {
                $where = 'Panel '.$recipe->panelId().' slot `'.$setting.'` from '.json_encode($record['origin']).': ';

                if ($item instanceof Closure) {
                    $mismatch = ClosureSignatureValidator::mismatch($item, $contract, $method);

                    if ($mismatch !== null) {
                        throw new DefinitionException($where.'a closure must match '.$contract.'::'.$method.'(), but '.$mismatch.'.');
                    }
                } elseif (! $item instanceof $contract && (! is_string($item) || ! is_subclass_of($item, $contract))) {
                    throw new DefinitionException($where.'expects '.$contract.', its class name or a closure with the signature of '.$contract.'::'.$method.'(), got '.LayerPrecedence::describe($item).'.');
                }
                $entries[] = $item;
            }
        }

        return $entries;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return list<T|class-string<T>>
     */
    private function components(PanelRecipe $recipe, string $setting, string $contract): array
    {
        $components = [];
        foreach ($recipe->layered($setting) as $record) {
            foreach (is_array($record['value']) ? $record['value'] : [] as $item) {
                if (! $item instanceof $contract && (! is_string($item) || ! is_subclass_of($item, $contract))) {
                    throw new DefinitionException('Panel '.$recipe->panelId().' expects '.$contract.' in '.$setting.' from '.json_encode($record['origin']).'.');
                }
                $components[] = $item;
            }
        }

        return $components;
    }

    /**
     * Resolvers the configuration lists for every panel.
     *
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return list<class-string<T>>
     *
     * @throws InvalidConfigurationException
     */
    private function configured(string $group, string $contract): array
    {
        $configured = [];

        foreach ($this->resolvers === null ? [] : ($this->resolvers)()[$group] as $class) {
            if (! is_subclass_of($class, $contract)) {
                throw new InvalidConfigurationException('azguard.defaults.'.$group.'.resolvers lists '.$class.', which must implement '.$contract.'.');
            }

            $configured[] = $class;
        }

        return $configured;
    }

    /** @return array<string, list<Field>> */
    private function fields(PanelRecipe $recipe): array
    {
        $fields = [];
        foreach (FieldTarget::cases() as $target) {
            $byName = [];
            foreach ($recipe->layered(PanelRecipe::FIELDS.'.'.$target->value) as $record) {
                $origin = $record['origin']['kind'];

                if ($record['origin']['plugin'] !== null) {
                    $origin .= ':'.$record['origin']['plugin'];
                }
                foreach (is_array($record['value']) ? $record['value'] : [] as $field) {
                    if (! $field instanceof Field) {
                        throw new DefinitionException('Panel '.$recipe->panelId().' expects Field objects.');
                    }
                    $name = $field->name();

                    if (isset($byName[$name])) {
                        throw new DefinitionException('Panel '.$recipe->panelId().' has duplicate '.$target->value.' field '.$name.' from '
                            .$byName[$name]->contributedBy().' and '.$origin.'.');
                    }
                    $byName[$name] = $field->withContribution($origin);
                }
            }
            $fields[$target->value] = array_values($byName);
        }

        return $fields;
    }

    /**
     * Builds the static catalog of a compiled panel from the sources of its recipe.
     *
     * @throws DefinitionException
     */
    public function catalog(Panel $panel, PanelRecipe $recipe, Container $container, ?DiscoverySnapshot $discovery = null): PanelCatalog
    {
        return PanelCatalog::build($panel, PanelSources::of($recipe, $container, $discovery), $container);
    }

    /**
     * @throws PluginConflictException
     * @throws InvalidConfigurationException when a value is outside its enum or range, in every environment
     */
    public function settings(PanelRecipe $recipe): PanelSettings
    {
        $defaults = [...PanelSettings::DEFAULTS, ...($this->defaults === null ? [] : ($this->defaults)())];
        $values = $origins = [];

        foreach (array_keys(PanelSettings::DEFAULTS) as $setting) {
            $resolved = LayerPrecedence::resolved($recipe, $setting);
            $values[$setting] = $resolved === null ? $defaults[$setting] : $resolved['value'];
            $origins[$setting] = $resolved === null ? 'default' : $resolved['origin'];
        }

        $panel = $recipe->panelId();
        $prefix = $values[PanelSettings::RESOURCE_PREFIX];
        $store = $values[PanelSettings::CACHE_STORE];
        $ttl = $values[PanelSettings::CACHE_TTL];
        $generation = $values[PanelSettings::CACHE_GENERATION];

        if ((! is_int($ttl) && $ttl !== null) || (is_int($ttl) && $ttl < 1)) {
            throw self::invalid('enum', $panel, PanelSettings::CACHE_TTL, $ttl, 'a positive number of seconds or null');
        }

        if (! is_int($generation) || $generation < 1) {
            throw self::invalid('enum', $panel, PanelSettings::CACHE_GENERATION, $generation, 'a positive integer');
        }

        if ($store !== null && $ttl === null) {
            throw InvalidConfigurationException::failing(
                'cache_ttl',
                'Panel "'.$panel.'" caches permission sets in the store '.LayerPrecedence::describe($store).' without a ttl: set cache.ttl.',
            );
        }

        return new PanelSettings(
            resourcePrefix: match (true) {
                is_string($prefix) => $prefix,
                $prefix === false => null,
                default => $panel,
            },
            cacheStore: is_string($store) ? $store : null,
            cacheTtl: $ttl,
            cacheGeneration: $generation,
            reads: self::enum(Reads::class, $panel, PanelSettings::READS, $values[PanelSettings::READS]),
            stateRefresh: self::enum(StateRefresh::class, $panel, PanelSettings::STATE_REFRESH, $values[PanelSettings::STATE_REFRESH]),
            traceDecisions: $values[PanelSettings::TRACE_DECISIONS] === true,
            origins: $origins,
        );
    }

    /**
     * Presentation options merged by top-level key with the precedence of scalar settings.
     *
     * @return array<string, mixed>
     *
     * @throws PluginConflictException
     */
    public function presentation(PanelRecipe $recipe): array
    {
        $byKey = [];

        foreach ($recipe->layered(PanelRecipe::PRESENTATION) as $record) {
            foreach (is_array($record['value']) ? $record['value'] : [] as $key => $value) {
                $byKey[(string) $key][] = ['setting' => $record['setting'], 'value' => $value, 'origin' => $record['origin']];
            }
        }

        $options = [];

        foreach ($byKey as $key => $records) {
            $options[$key] = LayerPrecedence::pick($recipe->panelId(), 'presentation.'.$key, $records)['value'];
        }

        return $options;
    }

    /**
     * Items of a list setting from every layer; a class named twice is kept once, at its first position.
     *
     * @return list<mixed>
     */
    public static function items(PanelRecipe $recipe, string $setting): array
    {
        $items = $seen = [];

        foreach ($recipe->items($setting) as $item) {
            if (is_string($item)) {
                if (isset($seen[$item])) {
                    continue;
                }

                $seen[$item] = true;
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param  array<string, Panel>  $panels
     *
     * @throws DefaultPanelConflictException when two default panels share a subject model
     */
    public function assertDefaults(array $panels): void
    {
        $defaults = array_values(array_filter($panels, static fn (Panel $panel): bool => $panel->isDefault()));

        foreach ($defaults as $position => $first) {
            foreach (array_slice($defaults, $position + 1) as $second) {
                $shared = $this->sharedModel($first, $second);

                if ($shared !== null) {
                    throw new DefaultPanelConflictException(
                        'Panels "'.$first->id().'" and "'.$second->id().'" are both the default panel of '.$shared
                        .': keep default() on one of them.',
                    );
                }
            }
        }
    }

    /**
     * The prefix dictionary of the application: a prefix is one segment that names exactly one panel.
     *
     * A prefix never equals the first segment of a static permission name of any panel, plugin contributions included:
     * such a name would read as a name with the prefix.
     *
     * @param  array<string, Panel>  $panels
     * @param  array<string, PanelCatalog>  $catalogs
     * @return array<string, string> prefix => panel id
     *
     * @throws PrefixConflictException when two panels resolve to the same prefix, the default one included, or a
     *                                 prefix is the first segment of a permission name
     */
    public function prefixes(array $panels, array $catalogs = []): array
    {
        $prefixes = [];

        foreach ($panels as $panel) {
            $prefix = $panel->prefix();

            if ($prefix === null) {
                continue;
            }

            if (isset($prefixes[$prefix])) {
                throw new PrefixConflictException(
                    'Panels "'.$prefixes[$prefix].'" and "'.$panel->id().'" both use the permission prefix "'.$prefix
                    .'": give one of them another resourcePrefix() or turn it off with resourcePrefix(false).',
                );
            }

            $prefixes[$prefix] = $panel->id();
        }

        foreach ($catalogs as $catalog) {
            foreach ($prefixes as $prefix => $owner) {
                $prefix = strval($prefix);
                $name = $catalog->nameWithFirstSegment($prefix);

                if ($name !== null) {
                    throw new PrefixConflictException(
                        'The permission prefix "'.$prefix.'" of panel "'.$owner.'" is the first segment of the permission "'.$name
                        .'" of panel "'.$catalog->panel().'": give the panel another resourcePrefix() or rename the permission.',
                    );
                }
            }
        }

        return $prefixes;
    }

    /**
     * @template TEnum of BackedEnum
     *
     * @param  class-string<TEnum>  $enum
     * @return TEnum
     *
     * @throws InvalidConfigurationException
     */
    private static function enum(string $enum, string $panel, string $setting, mixed $value): BackedEnum
    {
        $case = match (true) {
            $value instanceof $enum => $value,
            is_string($value) => $enum::tryFrom($value),
            default => null,
        };

        return $case ?? throw self::invalid(
            'enum',
            $panel,
            $setting,
            $value,
            'one of '.implode(', ', array_map(static fn (BackedEnum $case): string => (string) $case->value, $enum::cases())),
        );
    }

    private static function invalid(string $check, string $panel, string $setting, mixed $value, string $expected): InvalidConfigurationException
    {
        return InvalidConfigurationException::failing(
            $check,
            'Panel "'.$panel.'": setting "'.$setting.'" is '.LayerPrecedence::describe($value).', expected '.$expected.'.',
        );
    }

    private function sharedModel(Panel $first, Panel $second): ?string
    {
        foreach ($first->subjectModels() as $model) {
            foreach ($second->subjectModels() as $other) {
                if (is_a($model, $other, true) || is_a($other, $model, true)) {
                    return is_a($model, $other, true) ? $model : $other;
                }
            }
        }

        return null;
    }
}
