<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Internal\AuditSettings;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Configuration\Internal\Settings\SpaceProviders;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Http\Internal\Routing\HttpRoutePolicy;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Services\FingerprintVersions;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaSpaces;
use Chatom\Search\Internal\SearchProjectionSettings;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\SharedStorageException;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;
use Packman\Config\Data\CompileContext;

/**
 * Pure config → RuntimeDefinitions compiler. No database, no network,
 * no closures: the input is the `chatom` config array (config-cache safe) plus
 * provider FQCNs already listed there.
 */
#[Internal]
final class ConfigurationCompiler
{
    /** Core fallback of each driver type (DriversSection defaults): a plugin default driver replaces only these. */
    public const array DRIVER_FALLBACKS = ['broadcast' => 'null', 'storage' => 'null', 'push' => 'null', 'search' => 'null', 'presence' => 'array'];

    /**
     * Build stage 2 registries from compiled sections, without opening a database.
     *
     * @param  list<SchemaComponent>  $components
     * @param  array<string, class-string<Stage>>  $unsafeReplacements  "operation:core.stage" => handler; chatom's own tests only
     */
    public static function build(CompiledSections $sections, CompileContext $context, array $components = [], CompiledPluginGraph $plugins = new CompiledPluginGraph, array $unsafeReplacements = []): RuntimeDefinitions
    {
        FingerprintVersions::assertSupported(FingerprintVersions::CURRENT);
        $sections = self::withPluginContributions($sections, $plugins);
        HttpRoutePolicy::validate($sections->get(RouteSettings::class), $plugins, $sections->settings);
        $search = $sections->settings[SearchProjectionSettings::class] ?? null;
        $audit = $sections->settings[AuditSettings::class] ?? null;
        $recorders = $sections->settings[OperationRecorders::class] ?? null;

        if ($audit instanceof AuditSettings && $audit->enabled
            && (! isset($plugins->auditSinks[$audit->destination])
                || ($audit->destination === 'core.database' && $recorders instanceof OperationRecorders
                    && ! is_a($recorders->auditRecorder, IdempotentAuditSink::class, true)))) {
            throw InvalidConfigurationException::fromProblems(['chatom.audit.destination: IDEMPOTENT_AUDIT_SINK_REQUIRED']);
        }

        if ($search instanceof SearchProjectionSettings && $search->destination !== null
            && (! isset($plugins->searchProjections[$search->destination]) || ! isset($plugins->deliveries['core.search']))) {
            throw InvalidConfigurationException::fromProblems(['chatom.search_projection.destination: SEARCH_PROJECTION_SINK_REQUIRED']);
        }
        $storage = $sections->get(StorageSettings::class);
        $ids = $sections->get(IdStrategySettings::class);
        $providers = $sections->get(SpaceProviders::class);
        $channelTypes = $sections->get(ChannelTypeRegistry::class);
        self::assertGrantableActions($channelTypes, $plugins);
        $nodes = NodeRegistry::fromGraph($plugins);
        $spaces = self::compileSpaces(
            providers: $providers,
            storage: $storage,
            ids: $ids,
            channelTypes: $channelTypes,
            context: $context,
            sections: $sections,
            schemaActive: $components !== [],
            plugins: $plugins,
        );
        foreach ($spaces->all() as $space) {
            $pushKey = $space->driverOverride('push') ?? $sections->get(DriverSettings::class)->push;

            if ($pushKey !== 'null' && $plugins->driver('push', $pushKey) === null) {
                throw InvalidConfigurationException::fromProblems(['chatom.drivers.push: PUSH_DRIVER_REQUIRED']);
            }

            if ($pushKey !== 'null'
                && (! isset($plugins->deliveries['core.push']) || ! isset($plugins->deliveries['core.push.fanout']))) {
                throw InvalidConfigurationException::fromProblems(['chatom.push: PUSH_DELIVERY_HANDLER_REQUIRED']);
            }
        }
        PluginGraphCompiler::assertDatabases($plugins, self::spaceDrivers($spaces, $context));
        CapabilityCompiler::assertMessageFiles($spaces, $plugins);
        $capabilities = CapabilityCompiler::compile(
            spaces: $spaces,
            nodes: $nodes,
            config: ['models' => $storage->models, 'table_names' => $storage->tables],
            definitions: $plugins->capabilities,
        );
        $contributed = self::contextStages($context);
        foreach ($spaces->all() as $space) {
            array_push($contributed, ...$space->stages());
        }
        $operations = CoreOperations::definitions();
        foreach ($plugins->operations as $operation) {
            $operations[] = OperationChain::forPlugin($operation->id, $plugins->operationOwners[$operation->id], $operation->receipts);
        }
        $pipelines = (new PipelineCompiler)->compile(
            operations: $operations,
            contributed: $contributed,
            capabilities: array_values(array_unique([
                ...array_map(static fn (Capability $capability): string => $capability->value, Capability::cases()),
                ...$plugins->capabilityIds(),
            ])),
            unsafeReplacements: $unsafeReplacements,
            stageOwners: $plugins->stageOwners,
        );

        // An empty registry uses basic storage checks and table maps; the schema compiles only with components.
        if ($components === []) {
            $compiledSchema = new CompiledSchema(components: [], spaces: [], applicable: []);
        } else {
            [$schemaSpaces, $problems] = SchemaSpaces::from($spaces->all(), $context->connectionPrefixes, $plugins->capabilityIds());

            if ($problems !== []) {
                throw InvalidSchemaException::fromProblems($problems);
            }
            $compiledSchema = (new SchemaCompiler)->compile(
                $components,
                $schemaSpaces,
                $context->connectionIdentities,
                unconfiguredDefault: $context->connections === [] && $context->connectionIdentities === [] ? $context->defaultConnection : null,
            );
        }
        foreach ($spaces->all() as $space) {
            $alias = $space->aliasOfId();

            if ($alias === null) {
                continue;
            }
            $target = $spaces->get($alias);
            foreach (array_keys($compiledSchema->tableOwners()) as $logical) {
                if ($space->table($logical) !== $target->table($logical)) {
                    throw InvalidConfigurationException::forMessage("Space [{$space->getId()}] aliases [{$alias}] but table [{$logical}] does not share its storage identity.");
                }
            }
        }
        $digest = self::digest([
            'settings' => (new DefinitionsCodec)->encode($sections->settings),
            'spaces' => self::spaceDigest($spaces->all()),
            'capabilities' => self::capabilityDigest($capabilities),
            'pipelines' => (new DefinitionsCodec)->encode($pipelines),
            'compiled_schema' => (new DefinitionsCodec)->encode($compiledSchema),
            'plugins' => (new DefinitionsCodec)->encode($plugins),
        ]);

        return new RuntimeDefinitions(
            settings: $sections->settings,
            spaces: $spaces,
            capabilities: $capabilities,
            digest: $digest,
            schema: $sections->schema,
            unsafePaths: $sections->unsafePaths,
            pipelines: $pipelines,
            compiledSchema: $compiledSchema,
            plugins: $plugins,
        );
    }

    /**
     * Plugin contributions to sections a host also configures; the explicit host setting always wins: plugin space
     * providers, channel types (after presets and config), default space-entity models and default drivers (only
     * while the host keeps the core fallback). Idempotent: the loader applies it before building schema components.
     */
    public static function withPluginContributions(CompiledSections $sections, CompiledPluginGraph $plugins): CompiledSections
    {
        $settings = $sections->settings;
        $providers = $settings[SpaceProviders::class] ?? null;
        $channelTypes = $settings[ChannelTypeRegistry::class] ?? null;
        $storage = $settings[StorageSettings::class] ?? null;
        $drivers = $settings[DriverSettings::class] ?? null;

        if ($plugins->spaces !== [] && $providers instanceof SpaceProviders) {
            $settings[SpaceProviders::class] = new SpaceProviders($providers->default, array_values(array_unique([...$providers->providers, ...$plugins->spaces])));
        }

        if ($plugins->channelTypes !== [] && $channelTypes instanceof ChannelTypeRegistry) {
            $settings[ChannelTypeRegistry::class] = new ChannelTypeRegistry($channelTypes->all() + $plugins->channelTypes);
        }

        if ($plugins->models !== [] && $storage instanceof StorageSettings) {
            $settings[StorageSettings::class] = new StorageSettings($storage->tables, $storage->models + $plugins->models);
        }

        if ($plugins->driverDefaults !== [] && $drivers instanceof DriverSettings) {
            $names = [];
            foreach (self::DRIVER_FALLBACKS as $type => $fallback) {
                $current = $drivers->for($type);
                $names[$type] = $current === $fallback && isset($plugins->driverDefaults[$type]) ? $plugins->driverDefaults[$type] : $current;
            }
            $settings[DriverSettings::class] = new DriverSettings(...$names);
        }

        return new CompiledSections($settings, $sections->schema, $sections->unsafePaths);
    }

    /**
     * Every grant key of every channel type is a core ChannelAction or an action a plugin registered. Checked here,
     * not in the config section, because the section compiles before the plugin graph is known.
     */
    private static function assertGrantableActions(ChannelTypeRegistry $channelTypes, CompiledPluginGraph $plugins): void
    {
        $known = [...array_column(ChannelAction::cases(), 'value'), ...array_keys($plugins->channelActions)];

        foreach ($channelTypes->all() as $type => $definition) {
            foreach ($definition->grants as $role => $actions) {
                foreach ($actions as $action) {
                    if (! in_array($action, $known, true)) {
                        throw InvalidConfigurationException::forMessage(
                            "Channel type [{$type}] grants unknown action [{$action}] to role [{$role}]. Known actions: ".implode(', ', $known).'.',
                        );
                    }
                }
            }
        }
    }

    /** @return array<string, string> space id => database driver of its connection */
    private static function spaceDrivers(SpaceRegistry $spaces, CompileContext $context): array
    {
        $drivers = [];
        foreach ($spaces->all() as $id => $space) {
            $identity = $context->connectionIdentities[$space->connectionName()] ?? '';
            $drivers[$id] = str_starts_with($identity, 'unsupported:')
                ? explode('@', substr($identity, strlen('unsupported:')), 2)[0]
                : explode(':', $identity, 2)[0];
        }

        return $drivers;
    }

    private static function compileSpaces(
        SpaceProviders $providers,
        StorageSettings $storage,
        IdStrategySettings $ids,
        ChannelTypeRegistry $channelTypes,
        CompileContext $context,
        CompiledSections $sections,
        bool $schemaActive = false,
        CompiledPluginGraph $plugins = new CompiledPluginGraph,
    ): SpaceRegistry {
        $defaultClass = $providers->default;
        $providerClasses = $providers->providers;
        $builders = [];
        $instances = [];
        $register = static function (string $class) use (&$builders, &$instances, $sections, $plugins): void {
            /** @var class-string<ChatSpaceProvider> $class */
            $provider = new $class;
            $built = $provider->resolve($sections);
            $id = $built->getId();
            $plugins->assertMaterializedIdentity('spaces', $class, $id, $sections);

            if ($id === '') {
                throw InvalidConfigurationException::forMessage("Space provider [{$class}] did not set an id.");
            }

            try {
                SpaceId::from($id);
            } catch (InvalidCommandException $exception) {
                throw InvalidConfigurationException::forMessage("Space provider [{$class}] set an id that is not a space id: {$exception->getMessage()}");
            }

            if (array_key_exists($id, $builders)) {
                throw InvalidConfigurationException::forMessage("Duplicate space id [{$id}].");
            }

            $builders[$id] = $built;
            $instances[] = $provider;
        };

        $register($defaultClass);

        foreach ($providerClasses as $class) {
            if ($class === $defaultClass) {
                continue;
            }

            $register($class);
        }

        self::assertSpaceSettings($builders, $sections->get(PaginationLimits::class));

        // Materialize owners before aliases, regardless of provider registration
        // order. An alias inherits the resolved map, including default overrides.
        $ordered = [];
        $visiting = [];
        $visit = static function (string $id) use (&$visit, &$ordered, &$visiting, $builders): void {
            if (isset($ordered[$id]) || ! isset($builders[$id])) {
                return;
            }

            if (isset($visiting[$id])) {
                throw InvalidConfigurationException::forMessage("Space alias cycle includes [{$id}].");
            }
            $visiting[$id] = true;
            $target = $builders[$id]->aliasOfId();

            if ($target !== null) {
                $visit($target);
            }
            unset($visiting[$id]);
            $ordered[$id] = $builders[$id];
        };
        foreach (array_keys($builders) as $id) {
            $visit($id);
        }

        $frozen = [];

        foreach ($ordered as $id => $builder) {
            foreach ($plugins->capabilities as $capability) {
                // An unset feature takes the capability default (built-in feature defaults stay untouched).
                if (! $builder->featureIsSet($capability->id) && $builder->featureEnabled($capability->id) !== $capability->defaultEnabled) {
                    $builder->feature($capability->id, $capability->defaultEnabled);
                }
            }

            $aliasOf = $builder->aliasOfId();

            $prefix = $builder->tablePrefixValue();

            if ($prefix !== null) {
                self::assertSqlIdentifier($prefix, "spaces.{$id}.tablePrefix");
            }

            $materialized = $builder->materialize(
                tableNames: $storage->tables,
                models: $storage->models,
                defaultIdStrategy: $ids->default->value,
                defaultConnection: $context->defaultConnection,
                defaultMemberModel: $sections->get(ActorSettings::class)->userModel,
                aliasTarget: $aliasOf === null ? null : ($frozen[$aliasOf] ?? null),
            );

            foreach ($storage->tables as $key => $unused) {
                self::assertSqlIdentifier($materialized->table($key), "spaces.{$id}.tables.{$key}");
            }

            $allowed = $materialized->allowedChannelTypes();

            if ($allowed !== null) {
                foreach ($allowed as $type) {
                    if (! $channelTypes->has($type)) {
                        throw InvalidConfigurationException::forMessage(
                            "Space [{$id}] allows unknown channel type [{$type}].",
                        );
                    }
                }
            }

            if (! $channelTypes->has($materialized->channelTypeKey())) {
                throw InvalidConfigurationException::forMessage(
                    "Space [{$id}] uses unknown channel type [{$materialized->channelTypeKey()}].",
                );
            }

            $frozen[$id] = $materialized;
        }

        self::assertStorageIsolation($frozen, $schemaActive);

        foreach ($instances as $provider) {
            $provider->validate($frozen);
        }

        return new SpaceRegistry($frozen);
    }

    /** @param array<string, Space> $spaces */
    private static function assertSpaceSettings(array $spaces, PaginationLimits $pagination): void
    {
        $journal = new CompileJournal;
        $intBounds = [
            'messages.max_length' => [1, 100_000],
            'messages.max_nodes' => [1, 100_000],
            'messages.max_content_bytes' => [256, 16_777_216],
            'messages.max_depth' => [1, 64],
            'pagination.default_limit' => [1, 1000],
            'pagination.max_limit' => [1, 1000],
            'presence.heartbeat_ttl' => [1, 3600],
            'presence.typing_ttl' => [1, 600],
            'slow_mode' => [0, 86_400],
        ];

        foreach ($spaces as $id => $space) {
            foreach ($intBounds as $key => [$min, $max]) {
                $value = $space->settingValue($key);

                if ($value === null) {
                    continue;
                }
                $path = "spaces.{$id}.settings.{$key}";

                if (! is_int($value)) {
                    $journal->problem($path, 'must be an integer, got '.get_debug_type($value));
                } elseif ($value < $min || $value > $max) {
                    $journal->problem($path, "must be between {$min} and {$max}, got {$value}");
                }
            }

            $defaultLimit = $space->settingValue('pagination.default_limit');
            $maxLimit = $space->settingValue('pagination.max_limit');
            if (is_int($defaultLimit)) {
                $effectiveMax = is_int($maxLimit) ? $maxLimit : $pagination->maxLimit;
                if ($defaultLimit > $effectiveMax) {
                    $journal->problem("spaces.{$id}.settings.pagination.default_limit", 'must not exceed pagination.max_limit');
                }
            }

            $blocklist = $space->settingValue('content_filters.blocklist');
            if ($blocklist !== null) {
                $path = "spaces.{$id}.settings.content_filters.blocklist";
                if (! is_array($blocklist) || ! array_is_list($blocklist)) {
                    $journal->problem($path, 'must be a list of strings, got '.get_debug_type($blocklist));
                } else {
                    foreach ($blocklist as $index => $item) {
                        if (! is_string($item) || $item === '') {
                            $journal->problem($path, "item {$index} must be a non-empty string, got ".get_debug_type($item));
                            break;
                        }
                    }
                }
            }
        }
        $problems = $journal->problems();

        if ($problems !== []) {
            throw InvalidConfigurationException::fromProblems($problems);
        }
    }

    /**
     * @param  array<string, Space>  $spaces
     */
    private static function assertStorageIsolation(array $spaces, bool $schemaActive): void
    {
        $owners = [];

        foreach ($spaces as $id => $space) {
            $fingerprint = $space->storageFingerprint();
            $aliasOf = $space->aliasOfId();

            if ($aliasOf !== null) {
                if (! array_key_exists($aliasOf, $spaces)) {
                    throw InvalidConfigurationException::forMessage(
                        "Space [{$id}] aliases unknown space [{$aliasOf}].",
                    );
                }

                $target = $spaces[$aliasOf];

                if ($target->storageFingerprint() !== $fingerprint || $target->idStrategyKey() !== $space->idStrategyKey()) {
                    throw InvalidConfigurationException::forMessage(
                        "Space [{$id}] aliases [{$aliasOf}] but does not share its storage identity.",
                    );
                }

                continue;
            }

            // With active schema components StorageCollisionDetector owns the table-collision check.
            if (! $schemaActive && array_key_exists($fingerprint, $owners)) {
                throw SharedStorageException::forMessage(
                    "Space [{$id}] shares storage with [{$owners[$fingerprint]}]; name it as an alias with aliasOf() or give it dedicated tables or a distinct connection.",
                );
            }

            $owners[$fingerprint] = $id;
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function capabilityDigest(CapabilityRegistry $capabilities): array
    {
        $out = [];

        foreach ($capabilities->all() as $spaceId => $spaceCapabilities) {
            $states = [];

            foreach ($spaceCapabilities->all() as $name => $state) {
                $states[$name] = $state->value;
            }

            ksort($states);
            $out[$spaceId] = $states;
        }

        ksort($out);

        return $out;
    }

    /**
     * @param  array<string, Space>  $spaces
     * @return array<string, array<string, mixed>>
     */
    private static function spaceDigest(array $spaces): array
    {
        $out = [];

        foreach ($spaces as $id => $space) {
            $storage = $space->storageIdentity();
            $out[$id] = [
                'alias_of' => $space->aliasOfId(),
                'channel_type' => $space->channelTypeKey(),
                'connection' => $storage['connection'],
                'id_strategy' => $space->idStrategyKey(),
                'tables' => [
                    'channels' => $storage['channels'],
                    'members' => $storage['members'],
                    'messages' => $storage['messages'],
                ],
            ];
        }

        ksort($out);

        return $out;
    }

    public static function assertSqlIdentifier(string $name, string $key): void
    {
        if (strlen($name) > 63 || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
            throw InvalidConfigurationException::forMessage(
                "{$key} [{$name}] is not a valid SQL identifier (letters, digits, underscore; max 63).",
            );
        }
    }

    /**
     * @param  array<int|string, mixed>  $payload
     */
    private static function digest(array $payload): string
    {
        return hash('sha256', json_encode(
            self::canonicalize($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @return array<int|string, mixed>
     */
    private static function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalize($item);
            }
        }

        ksort($value);

        return $value;
    }

    /** @return list<StageDefinition> */
    private static function contextStages(CompileContext $context): array
    {
        $stages = $context->extras['stages'] ?? [];

        if (! is_array($stages)) {
            return [];
        }

        return array_values(array_filter(
            $stages,
            static fn (mixed $stage): bool => $stage instanceof StageDefinition,
        ));
    }
}
