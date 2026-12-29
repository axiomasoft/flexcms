<?php

declare(strict_types=1);

namespace Chatom\Spaces;

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Services\SpaceStorage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A space value object built fluently (Filament-style mutable builder, NOT
 * readonly): it carries one embedding's table map, model map, feature flags and
 * id strategy. A space is the storage/isolation axis, strictly separate
 * from a channel type (the behaviour axis). Unset values fall back to the global
 * chatom config, so a space only declares what it overrides.
 *
 * Compiler input stays mutable. `materialize()` returns a frozen clone whose
 * table/model/id-strategy getters no longer read live config.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class Space
{
    /**
     * @param  list<StageDefinition>  $stages
     * @param  array<string, string>  $tableMap  base entity key => physical table name
     * @param  array<string, class-string>  $modelMap  entity key => model class
     * @param  array<string, bool>  $features  feature flag overrides
     * @param  array<string, scalar|array<array-key, mixed>|null>  $settings  per-space setting overrides
     * @param  array<string, class-string>  $policyMap  entity key (channel|message) => policy class
     * @param  array<string, string>  $driverMap  driver kind (broadcast|push) => driver name
     * @param  array<int, string>|null  $allowedChannelTypes  channel-type keys this space allows, or null for all
     * @param  array<string, string>|null  $tableOverrides  explicit tables() map frozen at materialization
     */
    public function __construct(
        private string $id = '',
        private ?string $hostModel = null,
        private bool $hasMembers = true,
        private ?string $memberModel = null,
        private string $channelType = 'messaging',
        private ?string $idStrategy = null,
        private ?string $tablePrefix = null,
        private array $tableMap = [],
        private array $modelMap = [],
        private array $features = [],
        private array $settings = [],
        private array $policyMap = [],
        private array $driverMap = [],
        private ?array $allowedChannelTypes = null,
        private ?string $aliasOf = null,
        private ?string $connection = null,
        private bool $frozen = false,
        private ?bool $ownsTables = null,
        private array $stages = [],
        private ?array $tableOverrides = null,
    ) {}

    public function id(string $id): self
    {
        $this->assertMutable();
        $this->id = $id;

        return $this;
    }

    public function spaceId(): SpaceId
    {
        return SpaceId::from($this->getId());
    }

    public function host(string $model): self
    {
        $this->assertMutable();
        $this->hostModel = $model;

        return $this;
    }

    public function members(string $model): self
    {
        $this->assertMutable();
        $this->hasMembers = true;
        $this->memberModel = $model;

        return $this;
    }

    public function withoutMembers(): self
    {
        $this->assertMutable();
        $this->hasMembers = false;
        $this->memberModel = null;

        return $this;
    }

    public function channelType(string $type): self
    {
        $this->assertMutable();
        $this->channelType = $type;

        return $this;
    }

    public function idStrategy(string $strategy): self
    {
        $this->assertMutable();
        $this->idStrategy = $strategy;

        return $this;
    }

    public function tablePrefix(string $prefix): self
    {
        $this->assertMutable();
        $this->tablePrefix = $prefix;

        return $this;
    }

    /**
     * Declare this space id as an explicit alias of another space's storage
     * boundary. Implicit sharing of tables is rejected at compile time.
     */
    public function aliasOf(string $spaceId): self
    {
        $this->assertMutable();
        $this->aliasOf = $spaceId;

        return $this;
    }

    /**
     * Name the Laravel database connection this space's atomic writes use.
     * Unset builders fall back to `database.default`; frozen copies never do.
     */
    public function connection(string $name): self
    {
        $this->assertMutable();
        $this->connection = $name;

        return $this;
    }

    /**
     * @param  array<string, string>  $map  base entity key => physical table name
     */
    public function tables(array $map): self
    {
        $this->assertMutable();
        $this->tableMap = $map;

        return $this;
    }

    /**
     * @param  array<string, class-string>  $map  entity key => model class
     */
    public function models(array $map): self
    {
        $this->assertMutable();
        $this->modelMap = $map;

        return $this;
    }

    /**
     * Override the authorization policy for this space's channels and/or messages
     * (custom logic on top of the channel-type grants). Keys are entity keys
     * ('channel'|'message'); each class must extend the matching default policy.
     *
     * @param  array<string, class-string>  $map  entity key => policy class
     */
    public function policies(array $map): self
    {
        $this->assertMutable();
        $this->policyMap = $map;

        return $this;
    }

    /**
     * Override the infrastructure driver of a kind for this space (space-override
     * ?? global): the named driver is used instead of the configured default. Only
     * 'broadcast' and 'push' are wired to a consumer today; other kinds are stored
     * as declarative data until a consumer reads them.
     */
    public function driver(string $kind, string $name): self
    {
        $this->assertMutable();
        $this->driverMap[$kind] = $name;

        return $this;
    }

    /**
     * @param  array<string, string>  $map  driver kind => driver name
     */
    public function drivers(array $map): self
    {
        $this->assertMutable();
        $this->driverMap = [...$this->driverMap, ...$map];

        return $this;
    }

    /**
     * Restrict the channel types this space may create to the given keys; any
     * other type is rejected by ChannelService::create(). Unset (null) allows
     * every registered type (space-override ?? global).
     *
     * @param  array<int, string>  $keys
     */
    public function channelTypes(array $keys): self
    {
        $this->assertMutable();
        $this->allowedChannelTypes = $keys;

        return $this;
    }

    /**
     * @param  array<string, bool>  $flags
     */
    public function features(array $flags): self
    {
        $this->assertMutable();
        $this->features = $flags;

        return $this;
    }

    public function feature(string $name, bool $on = true): self
    {
        $this->assertMutable();
        $this->features[$name] = $on;

        return $this;
    }

    public function featureIsSet(string $name): bool
    {
        return array_key_exists($name, $this->features);
    }

    public function stage(StageDefinition $stage): self
    {
        $this->assertMutable();
        $this->stages[] = $stage;

        return $this;
    }

    /** @return list<StageDefinition> */
    public function stages(): array
    {
        return array_map(fn (StageDefinition $stage): StageDefinition => new StageDefinition(
            id: $stage->id,
            operations: $stage->operations,
            phase: $stage->phase,
            handler: $stage->handler,
            after: $stage->after,
            before: $stage->before,
            requires: $stage->requires,
            effects: $stage->effects,
            channelTypes: $stage->channelTypes,
            spaces: [$this->id],
        ), $this->stages);
    }

    /** @param scalar|array<array-key, mixed>|null $value */
    public function setting(string $key, mixed $value): self
    {
        $this->assertMutable();
        $this->settings[$key] = $value;

        return $this;
    }

    /**
     * @param  array<string, scalar|array<array-key, mixed>|null>  $values
     */
    public function settings(array $values): self
    {
        $this->assertMutable();
        $this->settings = [...$this->settings, ...$values];

        return $this;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * The explicit table prefix for this space, or null when none was set (the
     * space then relies on an explicit table map or the global defaults).
     */
    public function tablePrefixValue(): ?string
    {
        return $this->tablePrefix;
    }

    /**
     * Whether this space writes to its own per-space tables rather than the
     * shared default-space schema: it carries a prefix or an explicit table map.
     */
    public function hasOwnTables(): bool
    {
        return $this->ownsTables ?? ($this->tablePrefix !== null || $this->tableMap !== []);
    }

    /**
     * Resolve a physical table name for a base entity key: explicit map wins,
     * then a space prefix ("{prefix}_{base}"), else the global default table.
     * Frozen copies never read live config.
     */
    /**
     * The explicit `tables([...])` map only; materialization fills the rest of {@see table()} from the prefix or
     * the global names, which the schema compiler derives itself.
     *
     * @return array<string, string> logical table => physical table name
     */
    public function tableOverrides(): array
    {
        return $this->tableOverrides ?? $this->tableMap;
    }

    public function table(string $base): string
    {
        if (array_key_exists($base, $this->tableMap)) {
            return $this->tableMap[$base];
        }

        if ($this->tablePrefix !== null) {
            return "{$this->tablePrefix}_{$base}";
        }

        throw FrozenDefinitionException::forMessage(
            "Compiled space [{$this->id}] has no table for [{$base}].",
        );
    }

    /**
     * Resolve the model class bound to an entity key: space map wins, else the
     * global default model (swappable per). Frozen copies never read live config.
     *
     * @return class-string
     */
    public function model(string $entity): string
    {
        if (array_key_exists($entity, $this->modelMap)) {
            return $this->modelMap[$entity];
        }

        throw FrozenDefinitionException::forMessage(
            "Compiled space [{$this->id}] has no model for [{$entity}].",
        );
    }

    /**
     * The policy class this space overrides for an entity key ('channel'|'message'),
     * or null when the space keeps the default policy (space-override ?? global).
     *
     * @return class-string|null
     */
    public function policyFor(string $entity): ?string
    {
        return $this->policyMap[$entity] ?? null;
    }

    /**
     * The driver name this space overrides for an infrastructure kind, or null
     * when the space keeps the configured default (space-override ?? global) so
     * the ChatManager resolves chatom.drivers.{kind}.
     *
     * Reality: the 'broadcast', 'push' and 'storage' overrides are wired to a
     * consumer (broadcasting stages, NotifyOfflineMembers, a companion service).
     * A 'search' override is read by SearchService where a
     * search driver is configured; with the Null search driver it is inert.
     */
    public function driverOverride(string $kind): ?string
    {
        return $this->driverMap[$kind] ?? null;
    }

    /**
     * The channel-type keys this space restricts creation to, or null when every
     * registered type is allowed (space-override ?? global). This is an extra scope
     * on top of the channel-type existence check; the internal 'direct' type is not
     * subject to it (direct() is a dedicated special-type API).
     *
     * @return array<int, string>|null
     */
    public function allowedChannelTypes(): ?array
    {
        return $this->allowedChannelTypes;
    }

    /**
     * The id strategy key for this space (uuid7|ulid|bigint), falling back to
     * the global default. Frozen copies never read live config.
     */
    public function idStrategyKey(): string
    {
        if ($this->idStrategy !== null) {
            return $this->idStrategy;
        }

        throw FrozenDefinitionException::forMessage(
            "Compiled space [{$this->id}] has no id strategy.",
        );
    }

    public function aliasOfId(): ?string
    {
        return $this->aliasOf;
    }

    /**
     * The named connection for this space's storage boundary. Frozen copies
     * never read live `database.default`.
     */
    public function connectionName(): string
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        throw FrozenDefinitionException::forMessage(
            "Compiled space [{$this->id}] has no database connection.",
        );
    }

    /**
     * Compiled connection + channel tables. Aliases must match this
     * identity; independent spaces may not.
     */
    /**
     * @return array{connection: string, channels: string, members: string, messages: string}
     */
    public function storageIdentity(): array
    {
        $storage = $this->storage();

        return [
            'connection' => $storage->connection,
            'channels' => $storage->channels,
            'members' => $storage->members,
            'messages' => $storage->messages,
        ];
    }

    private function storage(): SpaceStorage
    {
        return new SpaceStorage(
            connection: $this->connectionName(),
            channels: $this->table('channels'),
            members: $this->table('members'),
            messages: $this->table('messages'),
        );
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    /**
     * Physical storage identity used to detect implicit shared tables.
     * Includes the named connection so two dedicated databases with overlapping
     * table names remain independent.
     */
    public function storageFingerprint(): string
    {
        return $this->storage()->fingerprint();
    }

    /**
     * Return a frozen clone with table/model/id-strategy values resolved from the
     * compiled config maps so later config() mutation cannot change the snapshot.
     *
     * @param  array<string, string>  $tableNames
     * @param  array<string, class-string>  $models
     */
    public function materialize(
        array $tableNames,
        array $models,
        string $defaultIdStrategy,
        string $defaultConnection,
        ?string $defaultMemberModel = null,
        ?self $aliasTarget = null,
    ): self {
        $this->assertKnownModelKeys(array_keys($this->modelMap), array_keys($models));
        $copy = clone $this;
        $copy->ownsTables = $this->hasOwnTables();

        if ($aliasTarget instanceof Space) {
            $copy->modelMap += $aliasTarget->modelMap;
            $copy->connection ??= $aliasTarget->connection;
            $copy->idStrategy ??= $aliasTarget->idStrategy;
            $copy->tableMap += $aliasTarget->tableMap;
            $copy->tablePrefix ??= $aliasTarget->tablePrefix;
        }
        $copy->tableOverrides = $this->id === 'default' ? [...$tableNames, ...$this->tableOverrides()] : $this->tableOverrides();

        if ($this->id === 'default') {
            $copy->tableMap = [...$tableNames, ...$copy->tableMap];
        }
        $copy->tablePrefix ??= $this->id === 'default' ? 'chatom' : null;
        $copy->frozen = false;

        foreach ($tableNames as $key => $name) {
            if (array_key_exists($key, $copy->tableMap)) {
                continue;
            }

            if ($copy->tablePrefix !== null) {
                $copy->tableMap[$key] = "{$copy->tablePrefix}_{$key}";

                continue;
            }

            // A space that already owns its channels table must not inherit the
            // default receipt table when the global map gains `receipts`.
            $channels = $copy->tableMap['channels'] ?? null;

            if ($key === 'receipts' && is_string($channels) && str_ends_with($channels, '_channels')) {
                $copy->tableMap[$key] = substr($channels, 0, -strlen('_channels')).'_receipts';

                continue;
            }

            $copy->tableMap[$key] = $name;
        }

        foreach ($models as $key => $class) {
            $copy->modelMap[$key] ??= $class;
        }

        $copy->idStrategy ??= $defaultIdStrategy;
        $copy->connection ??= $defaultConnection;
        $copy->memberModel ??= $defaultMemberModel;
        $copy->frozen = true;

        return $copy;
    }

    /**
     * An unknown model key would be ignored and the entity would silently keep the default model, so writes of
     * this space would land in the default tables.
     *
     * @param  list<string>  $given
     * @param  list<string>  $known
     */
    private function assertKnownModelKeys(array $given, array $known): void
    {
        $unknown = array_values(array_diff($given, $known));

        if ($unknown !== []) {
            throw InvalidConfigurationException::forMessage(sprintf(
                'Space [%s] models() has unknown key(s) [%s]; known keys: %s.',
                $this->id, implode(', ', $unknown), implode(', ', $known),
            ));
        }
    }

    private function assertMutable(): void
    {
        if ($this->frozen) {
            throw FrozenDefinitionException::forMessage(
                "Compiled space [{$this->id}] is frozen and cannot be mutated.",
            );
        }
    }

    /**
     * Whether a feature is enabled for this space. Space-level overrides win
     * over the per-feature defaults.
     */
    public function featureEnabled(string $name): bool
    {
        if (array_key_exists($name, $this->features)) {
            return $this->features[$name];
        }

        return match ($name) {
            'members' => $this->hasMembers,
            'reactions', 'pins', 'reads', 'extra_data' => true,
            'threads', 'mixed_members' => false,
            default => false,
        };
    }

    /**
     * The member model for this space, or null when members are
     * disabled. Defaults to the application's user model.
     */
    public function memberModel(): ?string
    {
        if (! $this->hasMembers) {
            return null;
        }

        return $this->memberModel;
    }

    public function channelTypeKey(): string
    {
        return $this->channelType;
    }

    /**
     * Resolve a per-space setting by dotted key (without the "chatom." prefix):
     * a space override wins, else the global chatom config, else the default.
     */
    /** @return scalar|array<array-key, mixed>|null */
    public function settingValue(string $key): mixed
    {
        return $this->settings[$key] ?? null;
    }

    public function hostModel(): ?string
    {
        return $this->hostModel;
    }
}
