<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal\Query;

use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use PDO;
use WeakMap;

/**
 * Caches exact-predicate table column metadata per physical PDO handle and connection/schema identity so
 * `PRAGMA table_xinfo` / `information_schema.columns` runs once per (PDO, table) instead of every `visibleTo()` call.
 */
#[Internal]
final class PredicateSchemaCache
{
    /** @var WeakMap<PDO, array<string, array<string, string>>>|null */
    private static ?WeakMap $byPdo = null;

    private function __construct() {}

    /**
     * Returns lowercase column types keyed by column name for the model's table.
     *
     * @return array<string, string>
     */
    public static function columnsFor(Model $model): array
    {
        $pdo = self::pdoOf($model);
        $cacheKey = self::tableKey($model);
        $map = self::map();

        if (isset($map[$pdo][$cacheKey])) {
            return $map[$pdo][$cacheKey];
        }

        return self::load($model, $pdo, $cacheKey);
    }

    /**
     * Forces a fresh schema read for the model's table on its current PDO handle (for example after DDL changes).
     *
     * @return array<string, string>
     */
    public static function refreshFor(Model $model): array
    {
        return self::load($model, self::pdoOf($model), self::tableKey($model));
    }

    /** @return WeakMap<PDO, array<string, array<string, string>>> */
    private static function map(): WeakMap
    {
        if (self::$byPdo === null) {
            /** @var WeakMap<PDO, array<string, array<string, string>>> $map */
            $map = new WeakMap;
            self::$byPdo = $map;
        }

        return self::$byPdo;
    }

    /** @return array<string, string> */
    private static function load(Model $model, PDO $pdo, string $cacheKey): array
    {
        $columnTypes = [];

        foreach ($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()) as $definition) {
            $columnTypes[$definition['name']] = strtolower($definition['type_name']);
        }

        $map = self::map();
        $entries = $map[$pdo] ?? [];
        $entries[$cacheKey] = $columnTypes;
        $map[$pdo] = $entries;

        return $columnTypes;
    }

    private static function pdoOf(Model $model): PDO
    {
        $connection = $model->getConnection();
        $pdo = $connection->getRawPdo();

        return $pdo instanceof PDO ? $pdo : $connection->getPdo();
    }

    private static function tableKey(Model $model): string
    {
        $connection = $model->getConnection();
        $name = $connection->getName() ?? '';
        $database = $connection->getDatabaseName();
        $prefix = $connection->getTablePrefix();
        $searchPath = $connection->getConfig('search_path');
        $schema = $connection->getConfig('schema');
        $schemaPart = '';

        if (is_string($searchPath)) {
            $schemaPart = $searchPath;
        } elseif (is_array($searchPath)) {
            $parts = [];
            foreach ($searchPath as $part) {
                if (is_scalar($part)) {
                    $parts[] = (string) $part;
                }
            }
            $schemaPart = implode(',', $parts);
        } elseif (is_string($schema)) {
            $schemaPart = $schema;
        }

        return $name."\0".$database."\0".$prefix."\0".$schemaPart."\0".$model->getTable();
    }
}
