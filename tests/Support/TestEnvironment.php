<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Resolves isolated PostgreSQL 17 connection settings from environment variables
 * matching docker-compose.test.yml and GitHub Actions CI services.
 */
final class TestEnvironment
{
    public static function pgHost(string $cluster = 'app'): string
    {
        return self::env(sprintf('PG_%s_HOST', strtoupper($cluster)), '127.0.0.1');
    }

    public static function pgPort(string $cluster = 'app'): int
    {
        $default = match (strtolower($cluster)) {
            'control' => '55432',
            'receiver' => '55433',
            'issuer' => '55434',
            default => '55431',
        };

        return (int) self::env(sprintf('PG_%s_PORT', strtoupper($cluster)), $default);
    }

    public static function pgDatabase(string $cluster = 'app'): string
    {
        return self::env(sprintf('PG_%s_DB', strtoupper($cluster)), 'test_'.strtolower($cluster));
    }

    public static function pgUser(): string
    {
        return self::env('PG_USER', 'postgres');
    }

    public static function pgPassword(): string
    {
        return self::env('PG_PASSWORD', 'postgres_test_password');
    }

    /**
     * @return array<string, mixed>
     */
    public static function pgConnectionConfig(string $cluster = 'app'): array
    {
        return [
            'driver' => 'pgsql',
            'host' => self::pgHost($cluster),
            'port' => self::pgPort($cluster),
            'database' => self::pgDatabase($cluster),
            'username' => self::pgUser(),
            'password' => self::pgPassword(),
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
            'sslmode' => 'prefer',
        ];
    }

    public static function pgDsn(string $cluster = 'app'): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            self::pgHost($cluster),
            self::pgPort($cluster),
            self::pgDatabase($cluster),
        );
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);
        if (is_string($value) && $value !== '') {
            return $value;
        }
        $server = $_SERVER[$name] ?? $_ENV[$name] ?? null;
        if (is_string($server) && $server !== '') {
            return $server;
        }

        return $default;
    }
}
