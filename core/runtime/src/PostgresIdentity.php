<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use PDO;
use RuntimeException;
use WeakMap;

final class PostgresIdentity
{
    /** @var WeakMap<PDO, string>|null */
    private static ?WeakMap $verified = null;

    public static function verifyOnce(PDO $pdo, string $database, string $login, bool $restricted = false): void
    {
        /** @var WeakMap<PDO, string> $map */
        $map = self::$verified ?? new WeakMap;
        self::$verified = $map;
        $key = $database."\0".$login."\0".($restricted ? '1' : '0');
        if (($map[$pdo] ?? null) === $key) {
            return;
        }
        self::verify($pdo, $database, $login, $restricted);
        $map[$pdo] = $key;
    }

    public static function verify(PDO $pdo, string $database, string $login, bool $restricted = false): void
    {
        if ($database === '' || $login === '') {
            throw new RuntimeException('PostgreSQL requires an explicit database and login role.');
        }
        $result = $pdo->query(<<<'SQL'
            SELECT pg_catalog.current_database() AS database, session_user AS login, current_user AS role,
                   r.rolsuper, r.rolbypassrls, r.rolcanlogin, r.rolcreatedb, r.rolcreaterole, r.rolreplication
              FROM pg_catalog.pg_roles r WHERE r.rolname = current_user
            SQL);
        $row = $result === false ? false : $result->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row) || $row['database'] !== $database || $row['login'] !== $login || $row['role'] !== $login) {
            throw new RuntimeException('PostgreSQL database or login privileges do not match the configured identity.');
        }
        if ($restricted) {
            $unrestricted = ($row['rolsuper'] ?? true) !== false
                || ($row['rolbypassrls'] ?? true) !== false
                || ($row['rolcanlogin'] ?? false) !== true
                || (array_key_exists('rolcreatedb', $row) && $row['rolcreatedb'] !== false)
                || (array_key_exists('rolcreaterole', $row) && $row['rolcreaterole'] !== false)
                || (array_key_exists('rolreplication', $row) && $row['rolreplication'] !== false);
            if ($unrestricted) {
                throw new RuntimeException('PostgreSQL database or login privileges do not match the configured identity.');
            }
        }
    }
}
