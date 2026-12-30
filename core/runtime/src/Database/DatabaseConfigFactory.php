<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Database;

use FlexCMS\Kernel\Scope\SchemaSearchPath;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;

/**
 * Canonical PostgreSQL 19 connection set for one cell (05 §5.3.4, ADR-N36):
 *
 * - `control`      — control-plane catalog through PgBouncer 1.26.1 (`transaction` mode, :6432);
 * - `tenant`       — tenant data through PgBouncer (`transaction` mode, :6432) as `<cell>_runtime`;
 * - `pgsql_direct` — direct PostgreSQL (:5432) as `<cell>_migrator` for DDL / session-scoped work.
 *
 * Every connection pins non-persistent, natively prepared, prepare-disabled (`PQexecParams`, 1 RTT)
 * PDO handles, so no server-side prepared statement or session state crosses a pooled transaction.
 */
final readonly class DatabaseConfigFactory
{
    public const string CELL_PATTERN = '/\A[a-z][a-z0-9_]{0,30}\z/';

    public const int PGBOUNCER_PORT = 6432;

    public const int POSTGRES_PORT = 5432;

    /** Environment keys consumed by make(); hosts may pass a filtered `getenv()` snapshot. */
    public const array ENV_KEYS = [
        'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        'DB_PGBOUNCER_HOST', 'DB_PGBOUNCER_PORT',
        'DB_CONTROL_HOST', 'DB_CONTROL_PORT', 'DB_CONTROL_DATABASE', 'DB_CONTROL_USERNAME', 'DB_CONTROL_PASSWORD',
        'DB_DIRECT_HOST', 'DB_DIRECT_PORT', 'DB_MIGRATOR_USERNAME', 'DB_MIGRATOR_PASSWORD',
        'DB_SSLMODE', 'DB_SSLROOTCERT', 'DB_CONNECT_TIMEOUT',
    ];

    private const array SSL_MODES = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];

    /**
     * @param  array<string, mixed>  $env
     * @return array{control: array<string, mixed>, tenant: array<string, mixed>, pgsql_direct: array<string, mixed>}
     */
    #[\NoDiscard]
    public static function make(string $cellId, string $searchPath, array $env): array
    {
        if (preg_match(self::CELL_PATTERN, $cellId) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid cell id "%s".', $cellId));
        }
        if (trim($searchPath) === '') {
            throw new InvalidArgumentException('Cell search_path must not be empty.');
        }
        $normalizedPath = implode(',', SchemaSearchPath::from($searchPath)->schemas);

        $sslMode = self::string($env, 'DB_SSLMODE') ?? 'verify-full';
        if (! in_array($sslMode, self::SSL_MODES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid DB_SSLMODE "%s".', $sslMode));
        }

        $poolerHost = self::string($env, 'DB_PGBOUNCER_HOST') ?? self::string($env, 'DB_HOST') ?? '127.0.0.1';
        $poolerPort = self::port($env, 'DB_PGBOUNCER_PORT', self::PGBOUNCER_PORT);
        $database = self::string($env, 'DB_DATABASE') ?? $cellId;

        $base = static fn (string $name, string $host, int $port, string $db, string $user, ?string $password): array => [
            'driver' => 'pgsql',
            'url' => null,
            'host' => $host,
            'port' => $port,
            'database' => $db,
            'username' => $user,
            'password' => $password ?? '',
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => $normalizedPath,
            'sslmode' => $sslMode,
            'sslrootcert' => self::string($env, 'DB_SSLROOTCERT'),
            'connect_timeout' => self::port($env, 'DB_CONNECT_TIMEOUT', 5),
            'application_name' => $cellId.'-'.$name,
            'options' => self::pdoOptions(),
        ];

        return [
            'control' => $base(
                'control',
                self::string($env, 'DB_CONTROL_HOST') ?? $poolerHost,
                self::port($env, 'DB_CONTROL_PORT', $poolerPort),
                self::string($env, 'DB_CONTROL_DATABASE') ?? 'control',
                self::string($env, 'DB_CONTROL_USERNAME') ?? $cellId.'_runtime',
                self::password($env, 'DB_CONTROL_PASSWORD'),
            ),
            'tenant' => $base(
                'tenant',
                $poolerHost,
                $poolerPort,
                $database,
                self::string($env, 'DB_USERNAME') ?? $cellId.'_runtime',
                self::password($env, 'DB_PASSWORD'),
            ),
            'pgsql_direct' => $base(
                'direct',
                self::string($env, 'DB_DIRECT_HOST') ?? self::string($env, 'DB_HOST') ?? $poolerHost,
                self::port($env, 'DB_DIRECT_PORT', self::POSTGRES_PORT),
                $database,
                self::string($env, 'DB_MIGRATOR_USERNAME') ?? $cellId.'_migrator',
                self::password($env, 'DB_MIGRATOR_PASSWORD'),
            ),
        ];
    }

    /**
     * @return array<int, bool>
     */
    #[\NoDiscard]
    public static function pdoOptions(): array
    {
        return [
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
            Pgsql::ATTR_DISABLE_PREPARES => true,
        ];
    }

    /** @param array<string, mixed> $env */
    private static function string(array $env, string $key): ?string
    {
        $value = $env[$key] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @param array<string, mixed> $env */
    private static function password(array $env, string $key): string
    {
        $value = $env[$key] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $env */
    private static function port(array $env, string $key, int $default): int
    {
        $value = self::string($env, $key);
        if ($value === null) {
            return $default;
        }
        if (preg_match('/\A[1-9][0-9]{0,4}\z/', $value) !== 1 || (int) $value > 65_535) {
            throw new InvalidArgumentException(sprintf('Invalid numeric database setting %s.', $key));
        }

        return (int) $value;
    }
}
