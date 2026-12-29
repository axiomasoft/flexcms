<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Binding;

use InvalidArgumentException;
use JsonException;
use Packman\Attributes\Internal;
use PDO;
use RuntimeException;
use Tenant\Postgres\SchemaSearchPath;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Shared PostgreSQL runtime-role privilege and public.tenant_binding marker verification.
 */
#[Internal]
final class PostgresBindingChecks
{
    public static function verifyPdo(
        PDO $pdo,
        string $resourceRef,
        string $incarnation,
        string $recoveryGeneration,
        ?string $expectedDatabase = null,
        bool $checkSearchPath = false,
    ): void {
        // A lowered startup role and NOINHERIT membership can hide privileges
        // available through SET ROLE. Inspect every reachable role, including
        // column grants, ownership, relation metadata, and marker rows in 1 round-trip.
        $stmt = $pdo->query(<<<'SQL'
            WITH reachable_roles AS (
                SELECT oid, rolname, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls
                FROM pg_catalog.pg_roles
                WHERE pg_catalog.pg_has_role(current_user, oid, 'MEMBER')
                   OR pg_catalog.pg_has_role(session_user, oid, 'MEMBER')
            )
            SELECT
                pg_catalog.current_database() AS db_name,
                (pg_catalog.current_schemas(true))[1] AS first_schema,
                pg_catalog.current_setting('search_path') AS search_path,
                EXISTS (
                    SELECT 1
                    FROM reachable_roles
                    WHERE rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls
                       OR rolname IN (
                           'pg_execute_server_program',
                           'pg_write_server_files',
                           'pg_read_server_files',
                           'pg_signal_backend',
                           'pg_write_all_data',
                           'pg_read_all_data',
                           'pg_maintain'
                       )
                ) AS privileged,
                EXISTS (
                    SELECT 1
                    FROM reachable_roles AS runtime_role
                    WHERE pg_catalog.has_table_privilege(runtime_role.oid, 'public.tenant_binding', 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')
                       OR pg_catalog.has_any_column_privilege(runtime_role.oid, 'public.tenant_binding', 'INSERT,UPDATE,REFERENCES')
                       OR pg_catalog.has_schema_privilege(runtime_role.oid, 'public', 'CREATE')
                       OR pg_catalog.has_database_privilege(runtime_role.oid, pg_catalog.current_database(), 'CREATE')
                       OR EXISTS (
                           SELECT 1
                           FROM pg_catalog.pg_class AS relation
                           JOIN pg_catalog.pg_namespace AS namespace ON namespace.oid = relation.relnamespace
                           WHERE relation.oid = 'public.tenant_binding'::pg_catalog.regclass
                             AND runtime_role.oid IN (relation.relowner, namespace.nspowner)
                       )
                       OR EXISTS (
                           SELECT 1
                           FROM pg_catalog.pg_database
                           WHERE datname = pg_catalog.current_database()
                             AND datdba = runtime_role.oid
                       )
                ) AS writable,
                EXISTS (
                    SELECT 1
                    FROM pg_catalog.pg_class AS c
                    JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
                    WHERE n.nspname = 'public'
                      AND c.relname = 'tenant_binding'
                      AND c.relkind = 'r'
                      AND NOT c.relhasrules
                      AND NOT c.relrowsecurity
                      AND NOT c.relispartition
                      AND NOT EXISTS (
                          SELECT 1 FROM pg_catalog.pg_inherits WHERE inhparent = c.oid
                      )
                ) AS valid_relation,
                COALESCE(
                    (
                        SELECT pg_catalog.json_agg(
                            pg_catalog.json_build_object(
                                'protocol', m.protocol,
                                'owner_id', m.owner_id,
                                'resource_ref', m.resource_ref,
                                'incarnation', m.incarnation,
                                'recovery_generation', m.recovery_generation
                            )
                        )
                        FROM (
                            SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation
                            FROM ONLY public.tenant_binding
                            LIMIT 2
                        ) AS m
                    ),
                    '[]'::pg_catalog.json
                ) AS markers
            SQL);
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (! is_array($row)) {
            throw new RuntimeException('PostgreSQL binding verification query returned no row.');
        }

        if ($checkSearchPath) {
            self::validateSearchPath($row['first_schema'] ?? null, $row['search_path'] ?? null);
        }

        if ($expectedDatabase !== null) {
            $actualDatabase = $row['db_name'] ?? null;
            if (! is_string($actualDatabase) || $actualDatabase !== $expectedDatabase) {
                throw new RuntimeException('PostgreSQL connection database does not match signed route.');
            }
        }

        if (! in_array($row['privileged'] ?? null, [false, 'f'], true)) {
            throw new RuntimeException('Privileged runtime role.');
        }

        if (! in_array($row['writable'] ?? null, [false, 'f'], true)) {
            throw new RuntimeException('Runtime role can mutate binding or create schema objects.');
        }

        if (! in_array($row['valid_relation'] ?? null, [true, 't', 1, '1'], true)) {
            throw new RuntimeException('Instance marker relation is not an ordinary uninherited table.');
        }

        $markersRaw = $row['markers'] ?? null;
        if (is_string($markersRaw)) {
            try {
                $markers = json_decode($markersRaw, true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new RuntimeException('Instance marker payload is invalid.');
            }
        } elseif (is_array($markersRaw)) {
            $markers = $markersRaw;
        } else {
            throw new RuntimeException('Instance marker payload is invalid.');
        }

        $expectedMarker = [
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $resourceRef,
            'incarnation' => $incarnation,
            'recovery_generation' => $recoveryGeneration,
        ];

        if ($markers !== [$expectedMarker]) {
            throw new RuntimeException('Instance marker mismatch.');
        }
    }

    public static function assertCurrentDatabase(PDO $pdo, string $expectedDatabase): void
    {
        $stmt = $pdo->query('SELECT pg_catalog.current_database() AS db_name');
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        $actual = is_array($row) ? ($row['db_name'] ?? null) : null;
        if (! is_string($actual) || $actual !== $expectedDatabase) {
            throw new RuntimeException('PostgreSQL connection database does not match signed route.');
        }
    }

    public static function assertPgTempNotFirst(PDO $pdo): void
    {
        $stmt = $pdo->query("SELECT (pg_catalog.current_schemas(true))[1] AS first_schema, pg_catalog.current_setting('search_path') AS search_path");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        self::validateSearchPath(
            is_array($row) ? ($row['first_schema'] ?? null) : null,
            is_array($row) ? ($row['search_path'] ?? null) : null,
        );
    }

    private static function validateSearchPath(mixed $first, mixed $searchPath): void
    {
        if (! is_string($first) || $first === '' || str_starts_with($first, 'pg_temp') || ! is_string($searchPath)) {
            throw new RuntimeException('PostgreSQL search_path places pg_temp first or is invalid.');
        }

        $segments = self::parseCurrentSearchPath($searchPath);
        if (count($segments) < 2 || $segments[count($segments) - 1] !== 'pg_temp') {
            throw new RuntimeException('PostgreSQL search_path must explicitly pin pg_temp last.');
        }

        try {
            SchemaSearchPath::from($segments);
        } catch (InvalidArgumentException) {
            throw new RuntimeException('PostgreSQL search_path is invalid or unsafe.');
        }
    }

    /** @return list<string> */
    private static function parseCurrentSearchPath(string $searchPath): array
    {
        if ($searchPath === '' || preg_match('/[\x00-\x1f\x7f]/', $searchPath) === 1) {
            return [];
        }

        $segments = [];
        foreach (explode(',', $searchPath) as $raw) {
            $token = trim($raw, ' ');
            if (strlen($token) >= 2 && str_starts_with($token, '"') && str_ends_with($token, '"')) {
                $token = substr($token, 1, -1);
                if (str_contains($token, '"')) {
                    return [];
                }
            }
            $segments[] = $token;
        }

        return $segments;
    }
}
