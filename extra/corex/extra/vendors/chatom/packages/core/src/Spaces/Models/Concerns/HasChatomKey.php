<?php

declare(strict_types=1);

namespace Chatom\Spaces\Models\Concerns;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Config-driven primary key for default-space models.
 *
 * Deliberately NOT `use HasUuids` (footgun): a static framework trait would
 * hardcode the key type at class-definition time, breaking the per-space
 * "uuid7 | ulid | bigint" choice that lives in config('chatom.ids.default').
 * Instead this concern reads the strategy at runtime — initialize* configures
 * the key type, boot* fills a fresh key on `creating` when one was not supplied.
 *
 * @mixin Model
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
trait HasChatomKey
{
    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected static function chatomSettings(string $class): object
    {
        return Values::make(Container::getInstance(), $class);
    }

    /**
     * Configure key type for non-integer strategies. Called by Eloquent for
     * every fresh instance (Model::initializeTraits).
     */
    public function initializeHasChatomKey(): void
    {
        if ($this->usesGeneratedStringKey()) {
            $this->setKeyType('string');
            $this->setIncrementing(false);
        }
    }

    /**
     * Register a creating hook that generates the key for string strategies.
     */
    public static function bootHasChatomKey(): void
    {
        static::creating(function (Model $model): void {
            /** @var Model&self $model */
            if (! $model->usesGeneratedStringKey()) {
                return;
            }

            $key = $model->getKeyName();

            if ((bool) $model->getAttribute($key)) {
                return;
            }

            $model->setAttribute($key, $model->newChatomKey());
        });
    }

    /**
     * Whether $id is the canonical spelling of a key this model can hold. Look a row up only when it is: anything else
     * cannot exist and would otherwise be coerced by the driver (`01` finding 1) or rejected with a type error.
     */
    public function acceptsChatomKey(string $id): bool
    {
        return KeyShape::accepts($this->chatomIdStrategyKey(), $id);
    }

    /**
     * Generate a fresh key value for the configured string strategy.
     */
    protected function newChatomKey(): string
    {
        return match (IdStrategy::from($this->chatomIdStrategyKey())) {
            IdStrategy::Ulid => (string) Str::ulid(),
            default => (string) Str::uuid7(),
        };
    }

    /**
     * Whether the configured strategy uses an application-generated string key
     * (uuid7/ulid). The bigint strategy keeps Eloquent's auto-increment default.
     */
    protected function usesGeneratedStringKey(): bool
    {
        return IdStrategy::from($this->chatomIdStrategyKey()) !== IdStrategy::Bigint;
    }

    /**
     * The id strategy key (uuid7|ulid|bigint) that governs this model's key.
     *
     * Default-space models read the global default; the HasChatomSpace concern
     * overrides this to read the per-space strategy. Kept as a seam so the
     * key behaviour follows the same space that owns getTable().
     */
    protected function chatomIdStrategyKey(): string
    {
        return static::chatomSettings(IdStrategySettings::class)->default->value;
    }

    /**
     * Route Eloquent reads and writes through the compiled space connection.
     * Default-space models follow the `default` space; per-space
     * subclasses declare `$chatomSpace`.
     */
    public function getConnectionName(): ?string
    {
        if ($this->connection !== null) {
            return parent::getConnectionName();
        }

        if (! $this->usesSpaceConnection()) {
            return parent::getConnectionName();
        }

        $spaceId = $this->chatomConnectionSpaceId();

        if (! app()->bound(SpaceRegistry::class)) {
            return parent::getConnectionName();
        }

        $registry = resolve(SpaceRegistry::class);

        if (! $registry->has($spaceId)) {
            return parent::getConnectionName();
        }

        return $registry->get($spaceId)->connectionName();
    }

    private function usesSpaceConnection(): bool
    {
        return self::declaredConnectionProperty($this, 'chatomSpace') !== ''
            || self::declaredConnectionProperty($this, 'chatomEntity') !== '';
    }

    private static function declaredConnectionProperty(object $model, string $property): string
    {
        if ($property === 'chatomSpace') {
            $value = property_exists($model, 'chatomSpace') ? $model->chatomSpace : null;
        } else {
            $value = property_exists($model, 'chatomEntity') ? $model->chatomEntity : null;
        }

        return is_string($value) ? $value : '';
    }

    public function chatomSpaceId(): string
    {
        $id = $this->chatomConnectionSpaceId();

        if (app()->bound(SpaceRegistry::class) && resolve(SpaceRegistry::class)->has($id)) {
            $registry = resolve(SpaceRegistry::class);
            while ($registry->get($id)->aliasOfId() !== null) {
                $id = $registry->get($id)->aliasOfId();
            }
        }

        return $id;
    }

    private function chatomConnectionSpaceId(): string
    {
        if (method_exists($this, 'chatomSpaceName')) {
            $name = $this->chatomSpaceName();

            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        $declared = self::declaredConnectionProperty($this, 'chatomSpace');

        if ($declared !== '') {
            return $declared;
        }

        return 'default';
    }

    /**
     * Related model class for this instance's space, so eager loads and
     * relations stay on the same storage boundary as the parent row.
     *
     * @return class-string
     */
    protected function chatomRelatedModel(string $entity): string
    {
        if ($this->usesSpaceConnection() && app()->bound(SpaceRegistry::class)) {
            $registry = resolve(SpaceRegistry::class);
            $spaceId = $this->chatomConnectionSpaceId();

            if ($registry->has($spaceId)) {
                return $registry->get($spaceId)->model($entity);
            }
        }

        return static::chatomSettings(StorageSettings::class)->model($entity);
    }
}
