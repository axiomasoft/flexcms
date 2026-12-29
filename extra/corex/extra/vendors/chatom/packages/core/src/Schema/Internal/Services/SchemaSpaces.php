<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * Compiled spaces → schema spaces. Aliases are skipped (they write into their owner's tables; the compiler's collision
 * check still covers the owner). Called in the compile stage, never at request time.
 */
#[Internal]
final class SchemaSpaces
{
    public const string DEFAULT_PREFIX = 'chatom';

    /**
     * @param  iterable<Space>  $spaces  frozen compiled spaces
     * @param  array<string, string>  $connectionPrefixes  connection name => config('database.connections.<name>.prefix') ?? ''
     * @param  list<string>  $featureKeys  space feature keys components may read: capability ids of the plugin graph
     * @return array{0: list<SchemaSpace>, 1: list<string>} [schema spaces, problems]
     */
    public static function from(iterable $spaces, array $connectionPrefixes, array $featureKeys = []): array
    {
        $result = [];
        $problems = [];

        foreach ($spaces as $space) {
            $id = $space->getId();

            if (IdStrategy::tryFrom($space->idStrategyKey()) === null) {
                $problems[] = "space [{$id}]: id strategy [{$space->idStrategyKey()}] is not one of uuid7, ulid, bigint";

                continue;
            }

            if ($space->aliasOfId() !== null) {
                continue;
            }
            $isDefault = $id === 'default';
            $prefix = $space->tablePrefixValue() ?? ($isDefault ? self::DEFAULT_PREFIX : null);

            if ($prefix === null) {
                $problems[] = "space [{$id}]: a space with its own tables needs tablePrefix(); tables() only overrides single tables";

                continue;
            }

            $strategy = IdStrategy::from($space->idStrategyKey());

            $connection = $space->connectionName();
            $result[] = new SchemaSpace(
                id: $id,
                isDefault: $isDefault,
                connection: $connection,
                connectionPrefix: $connectionPrefixes[$connection] ?? '',
                idStrategy: $strategy,
                tablePrefix: $prefix,
                tables: $space->tableOverrides(),
                features: self::features($space, $featureKeys),
            );
        }

        return [$result, $problems];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, bool>
     */
    private static function features(Space $space, array $keys): array
    {
        $features = [];

        foreach (array_unique([...$keys, 'extension_child_storage']) as $key) {
            // Stateful nodes live in child tables unless the space opts out of the capability.
            $features[$key] = $key === 'extension_child_storage' && ! $space->featureIsSet($key) ? true : $space->featureEnabled($key);
        }
        ksort($features);

        return $features;
    }
}
