<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use PDO;

/** The owner profile pins one database and server without connector overrides or persistent PDO. */
#[Internal]
final class PostgresRoute
{
    public static function normalizePort(mixed $port): ?int
    {
        if (! is_int($port) && (! is_string($port) || preg_match('/\A[0-9]+\z/D', $port) !== 1)) {
            return null;
        }

        $port = (int) $port;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    public static function sameEndpoint(
        array $left,
        array $right,
        bool $matchDatabase = false,
        bool $matchUsername = false,
    ): bool {
        $leftPort = self::normalizePort($left['port'] ?? 5432);
        $rightPort = self::normalizePort($right['port'] ?? 5432);

        if ($leftPort === null || $rightPort === null || $leftPort !== $rightPort) {
            return false;
        }

        if (($left['host'] ?? null) !== ($right['host'] ?? null)) {
            return false;
        }

        if ($matchDatabase && ($left['database'] ?? null) !== ($right['database'] ?? null)) {
            return false;
        }

        if ($matchUsername && ($left['username'] ?? null) !== ($right['username'] ?? null)) {
            return false;
        }

        return true;
    }

    /** @var list<string> */
    private const array FORBIDDEN_DIRECT_KEYS = [
        'url',
        'read',
        'write',
        'direct',
        'connect_via_database',
        'connect_via_port',
        'server_options',
        'isolation_level',
        'timezone',
        'search_path',
        'schema',
        'synchronous_commit',
        'unix_socket',
        'sticky',
        'dsn',
    ];

    /** @var list<string> */
    public const array TLS_KEYS = ['sslmode', 'sslcert', 'sslkey', 'sslrootcert', 'sslcrl', 'sslpassword', 'channel_binding'];

    /** @var list<string> */
    private const array SSL_MODES = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];

    /** @var list<string> */
    private const array CHANNEL_BINDING_MODES = ['disable', 'prefer', 'require'];

    /** @var list<string> */
    private const array TLS_FILE_KEYS = ['sslcert', 'sslkey', 'sslrootcert', 'sslcrl'];

    /** @var list<string> */
    private const array KEEPALIVE_KEYS = ['keepalives', 'keepalives_idle', 'keepalives_interval', 'keepalives_count'];

    /** @param array<string, mixed> $route */
    public static function isDirect(array $route): bool
    {
        if (($route['driver'] ?? null) !== 'pgsql') {
            return false;
        }

        if (self::hasPersistentPdo($route) || self::hasUnsafeErrorMode($route)) {
            return false;
        }

        foreach (self::FORBIDDEN_DIRECT_KEYS as $override) {
            if (isset($route[$override])) {
                return false;
            }
        }

        $host = $route['host'] ?? null;
        if (! is_string($host) || $host === '' || preg_match('/[\x00-\x1f\x7f\s;\'\\\\]/', $host) === 1) {
            return false;
        }

        if (isset($route['sslmode']) && (! is_string($route['sslmode']) || ! in_array($route['sslmode'], self::SSL_MODES, true))) {
            return false;
        }

        if (isset($route['channel_binding']) && (! is_string($route['channel_binding']) || ! in_array($route['channel_binding'], self::CHANNEL_BINDING_MODES, true))) {
            return false;
        }

        foreach (self::TLS_FILE_KEYS as $key) {
            if (isset($route[$key]) && (! is_string($route[$key]) || $route[$key] === '' || preg_match('/[\x00-\x1f\x7f\s;\'\\\\]/', $route[$key]) === 1)) {
                return false;
            }
        }

        if (isset($route['sslpassword']) && (! is_string($route['sslpassword']) || $route['sslpassword'] === '' || preg_match('/[\x00-\x1f\x7f\s;\'\\\\]/', $route['sslpassword']) === 1)) {
            return false;
        }

        if (isset($route['charset']) && (! is_string($route['charset']) || preg_match('/^[A-Za-z0-9_-]+$/D', $route['charset']) !== 1)) {
            return false;
        }

        foreach (self::KEEPALIVE_KEYS as $key) {
            if (! isset($route[$key])) {
                continue;
            }
            $value = $route[$key];
            if ((! is_int($value) || $value < 0) && (! is_string($value) || preg_match('/\A[0-9]+\z/D', $value) !== 1)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $route */
    public static function hasPersistentPdo(array $route): bool
    {
        if (! array_key_exists('options', $route) || $route['options'] === null) {
            return false;
        }

        $options = $route['options'];
        if (! is_array($options)) {
            return true;
        }

        return array_key_exists(PDO::ATTR_PERSISTENT, $options) && $options[PDO::ATTR_PERSISTENT] !== false;
    }

    /** @param array<string, mixed> $route */
    private static function hasUnsafeErrorMode(array $route): bool
    {
        if (! array_key_exists('options', $route) || $route['options'] === null) {
            return false;
        }

        $options = $route['options'];
        if (! is_array($options)) {
            return true;
        }

        return array_key_exists(PDO::ATTR_ERRMODE, $options) && $options[PDO::ATTR_ERRMODE] !== PDO::ERRMODE_EXCEPTION;
    }

    /**
     * @param  array<string, mixed>  $route
     * @return array<string, mixed>
     */
    public static function enforceNonPersistent(array $route): array
    {
        if (self::hasPersistentPdo($route)) {
            throw new InvalidArgumentException('Persistent PDO connections (PDO::ATTR_PERSISTENT) are forbidden.');
        }

        if (self::hasUnsafeErrorMode($route)) {
            throw new InvalidArgumentException('Overriding PDO::ATTR_ERRMODE away from PDO::ERRMODE_EXCEPTION is forbidden.');
        }

        $options = is_array($route['options'] ?? null) ? $route['options'] : [];
        $options[PDO::ATTR_PERSISTENT] = false;
        $options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;
        $route['options'] = $options;

        return $route;
    }

    /**
     * Normalize direct route defaults before passing a cluster endpoint to Laravel ConnectionFactory.
     *
     * @param  array<string, mixed>  $route
     * @param  array<string, mixed>|null  $fallbackRoute
     * @return array<string, mixed>
     */
    public static function withConnectionDefaults(array $route, ?array $fallbackRoute = null): array
    {
        $route = self::enforceNonPersistent($route);
        if (! is_string($route['database'] ?? null) || $route['database'] === '') {
            $sameEndpoint = $fallbackRoute !== null && self::sameEndpoint($route, $fallbackRoute);
            $fallbackDb = $sameEndpoint && is_string($fallbackRoute['database'] ?? null) && $fallbackRoute['database'] !== ''
                ? $fallbackRoute['database']
                : 'postgres';
            $route['database'] = $fallbackDb;
        }
        if (! is_string($route['prefix'] ?? null)) {
            $route['prefix'] = '';
        }

        return $route;
    }

    /**
     * @param  array<string, mixed>  $route
     * @return array<string, mixed>
     */
    public static function redact(array $route): array
    {
        $redacted = [];
        foreach ($route as $key => $value) {
            $lower = strtolower($key);
            if (in_array($lower, ['password', 'sslkey', 'sslpassword'], true)) {
                $redacted[$key] = '[REDACTED]';
            } else {
                $redacted[$key] = $value;
            }
        }

        return $redacted;
    }
}
