<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Claim;

use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\OperationKey;
use WeakMap;

/** Shared key fence for the claim/provision cohort and optional lifecycle journal. */
#[Internal]
final class OperationKeys
{
    /** @var WeakMap<Connection, array<string, bool>>|null */
    private static ?WeakMap $existingTables = null;

    public static function lock(Connection $c, OperationKey $key, bool $lifecycle): void
    {
        $hash = $key->storageKey();
        $c->select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['tenant:operation:'.$hash]);
        $tables = $lifecycle ? ['tenant_pg_operations', 'tenant_pg_provision_attempts'] : ['tenant_pg_lifecycle_operations'];
        foreach ($tables as $table) {
            if (self::tableExists($c, $table) && $c->table($table)->where('key_hash', $hash)->exists()) {
                throw new ClaimConflict('Original operation key belongs to another kind.');
            }
        }
    }

    private static function tableExists(Connection $connection, string $table): bool
    {
        self::$existingTables ??= new WeakMap;
        $known = self::$existingTables[$connection] ?? [];
        if (($known[$table] ?? false) === true) {
            return true;
        }
        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return false;
        }
        $known[$table] = true;
        self::$existingTables[$connection] = $known;

        return true;
    }
}
