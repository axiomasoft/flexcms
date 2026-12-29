<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Database;

use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use PDO;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Data\ResourceDescriptor;

/** @internal Single source of truth for PostgreSQL route key policy and non-persistent PDO option enforcement. */
#[Internal]
final class DatabaseRoutePolicy
{
    /** @var list<string> */
    public const array REQUIRED_ROUTE_KEYS = ['host', 'database', 'username', 'password'];

    /** @var list<string> */
    public const array MATCHED_OPTIONAL_KEYS = ['port', 'sslmode', 'sslcert', 'sslkey', 'sslrootcert'];

    /** @var list<string> */
    public const array FORBIDDEN_ROUTE_KEYS = ['url', 'read', 'write', 'direct', 'unix_socket', 'sticky', 'dsn'];

    /** @var list<string> */
    public const array FORBIDDEN_CONNECTION_KEYS = [
        ...self::FORBIDDEN_ROUTE_KEYS,
        'connect_via_database',
        'connect_via_port',
        'search_path',
        'schema',
        'server_options',
    ];

    /** @var list<string> */
    public const array STRIPPED_ROUTING_KEYS = self::FORBIDDEN_CONNECTION_KEYS;

    /** @var list<string> */
    public const array FORBIDDEN_OPTION_KEYS = [
        'driver',
        ...self::REQUIRED_ROUTE_KEYS,
        'port',
        ...self::FORBIDDEN_CONNECTION_KEYS,
        'prefix',
        'sslmode',
        'sslcert',
        'sslkey',
        'sslrootcert',
    ];

    /** @var list<string> */
    public const array CENTRAL_DEFAULTS = [
        'application_name',
        'charset',
        'isolation_level',
        'prefix',
        'prefix_indexes',
        'synchronous_commit',
        'timezone',
    ];

    /** @var list<string> */
    private const array SSL_MODES = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];

    /** @var list<string> */
    private const array ISOLATION_LEVELS = ['read uncommitted', 'read committed', 'repeatable read', 'serializable'];

    /** @var list<string> */
    private const array SYNCHRONOUS_COMMIT_VALUES = ['on', 'off', 'local', 'remote_write', 'remote_apply'];

    /** @var list<string> */
    private const array DSN_SAFE_KEYS = ['host', 'database', 'charset', 'sslmode', 'sslcert', 'sslkey', 'sslrootcert'];

    /** @var list<string> */
    private const array KEEPALIVE_INT_KEYS = ['keepalives_idle', 'keepalives_interval', 'keepalives_count'];

    public static function purgeTenantConnections(DatabaseManager $databases): void
    {
        $names = ['tenant', 'tenant::read', 'tenant::write', 'tenant::direct'];
        foreach (array_keys($databases->getConnections()) as $name) {
            if ($name === 'tenant' || str_starts_with($name, 'tenant::')) {
                $names[] = $name;
            }
        }
        foreach (array_unique($names) as $name) {
            $databases->purge($name);
        }
    }

    public static function hasNonPersistentPdoOptions(mixed $rawOptions): bool
    {
        if ($rawOptions === null) {
            return true;
        }

        return is_array($rawOptions)
            && (! array_key_exists(PDO::ATTR_PERSISTENT, $rawOptions) || $rawOptions[PDO::ATTR_PERSISTENT] === false)
            && (! array_key_exists(PDO::ATTR_ERRMODE, $rawOptions) || $rawOptions[PDO::ATTR_ERRMODE] === PDO::ERRMODE_EXCEPTION);
    }

    /** @return array<int|string, mixed> */
    public static function nonPersistentPdoOptions(mixed $rawOptions): array
    {
        if ($rawOptions === null) {
            return [
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ];
        }

        if (! self::hasNonPersistentPdoOptions($rawOptions)) {
            throw new TenantFailure('facility_configuration');
        }

        /** @var array<int|string, mixed> $options */
        $options = $rawOptions;
        $options[PDO::ATTR_PERSISTENT] = false;
        $options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;

        return $options;
    }

    /** @param array<string, mixed> $route */
    public static function assertNoForbiddenRouteKeys(array $route): void
    {
        foreach (self::FORBIDDEN_ROUTE_KEYS as $key) {
            if (array_key_exists($key, $route)) {
                throw new InvalidArgumentException('facility_configuration');
            }
        }
    }

    /** @param array<string, mixed> $options */
    public static function assertNoForbiddenOptionKeys(array $options): void
    {
        foreach (self::FORBIDDEN_OPTION_KEYS as $key) {
            if (array_key_exists($key, $options)) {
                throw new InvalidArgumentException('routing keys in options');
            }
        }
    }

    /** @param array<string, mixed> $route */
    public static function assertRouteCredentials(array $route): void
    {
        foreach (self::REQUIRED_ROUTE_KEYS as $key) {
            $value = $route[$key] ?? null;
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException('unsupported_capability');
            }
        }
    }

    /** @param array<string, mixed> $config */
    public static function assertSafeConfigValues(array $config, bool $asTenantFailure = false): void
    {
        foreach (self::DSN_SAFE_KEYS as $key) {
            if (! array_key_exists($key, $config) || $config[$key] === null) {
                continue;
            }
            $value = $config[$key];
            if (! is_string($value) || $value === '' || preg_match('/[\x00-\x1f\x7f\s;\'\\\\]/', $value) === 1) {
                self::failConfiguration($asTenantFailure);
            }
        }

        if (array_key_exists('sslmode', $config) && $config['sslmode'] !== null) {
            if (! is_string($config['sslmode']) || ! in_array($config['sslmode'], self::SSL_MODES, true)) {
                self::failConfiguration($asTenantFailure);
            }
        }

        if (array_key_exists('charset', $config) && $config['charset'] !== null) {
            if (! is_string($config['charset']) || preg_match('/^[A-Za-z0-9_-]+$/D', $config['charset']) !== 1) {
                self::failConfiguration($asTenantFailure);
            }
        }

        if (array_key_exists('keepalives', $config) && $config['keepalives'] !== null) {
            $keepalives = $config['keepalives'];
            if (! is_bool($keepalives) && $keepalives !== 0 && $keepalives !== 1 && $keepalives !== '0' && $keepalives !== '1') {
                self::failConfiguration($asTenantFailure);
            }
        }

        foreach (self::KEEPALIVE_INT_KEYS as $key) {
            if (! array_key_exists($key, $config) || $config[$key] === null) {
                continue;
            }
            $value = $config[$key];
            if ((! is_int($value) || $value < 0) && (! is_string($value) || preg_match('/\A[0-9]+\z/D', $value) !== 1)) {
                self::failConfiguration($asTenantFailure);
            }
        }

        if (array_key_exists('isolation_level', $config) && $config['isolation_level'] !== null) {
            if (! is_string($config['isolation_level']) || ! in_array(strtolower($config['isolation_level']), self::ISOLATION_LEVELS, true)) {
                self::failConfiguration($asTenantFailure);
            }
        }

        if (array_key_exists('synchronous_commit', $config) && $config['synchronous_commit'] !== null) {
            if (! is_string($config['synchronous_commit']) || ! in_array(strtolower($config['synchronous_commit']), self::SYNCHRONOUS_COMMIT_VALUES, true)) {
                self::failConfiguration($asTenantFailure);
            }
        }

        if (array_key_exists('timezone', $config) && $config['timezone'] !== null) {
            if (! is_string($config['timezone'])
                || $config['timezone'] === ''
                || strlen($config['timezone']) > 64
                || preg_match('/\A[A-Za-z0-9_\/+\-:]+\z/D', $config['timezone']) !== 1) {
                self::failConfiguration($asTenantFailure);
            }
        }

        if (array_key_exists('application_name', $config) && $config['application_name'] !== null) {
            if (! is_string($config['application_name'])
                || strlen($config['application_name']) > 128
                || preg_match('/[\x00-\x1f\x7f\'\\\\]/', $config['application_name']) === 1) {
                self::failConfiguration($asTenantFailure);
            }
        }
    }

    /** @param array<string, mixed> $effectiveConfig */
    public static function assertNoForbiddenConnectionKeys(array $effectiveConfig): void
    {
        foreach (self::FORBIDDEN_CONNECTION_KEYS as $forbidden) {
            if (array_key_exists($forbidden, $effectiveConfig)) {
                throw new TenantFailure('facility_configuration');
            }
        }
    }

    /** @param array<string, mixed> $effectiveConfig */
    public static function assertConnectionMatchesDescriptor(array $effectiveConfig, ResourceDescriptor $descriptor): void
    {
        self::assertNoForbiddenConnectionKeys($effectiveConfig);
        self::assertSafeConfigValues($effectiveConfig, asTenantFailure: true);

        self::nonPersistentPdoOptions($descriptor->route['options'] ?? null);
        self::nonPersistentPdoOptions($descriptor->options['options'] ?? null);

        foreach (self::REQUIRED_ROUTE_KEYS as $key) {
            if (! isset($effectiveConfig[$key], $descriptor->route[$key]) || $effectiveConfig[$key] !== $descriptor->route[$key]) {
                throw new TenantFailure('facility_configuration');
            }
        }
        foreach (self::MATCHED_OPTIONAL_KEYS as $key) {
            if (($effectiveConfig[$key] ?? null) !== ($descriptor->route[$key] ?? null)) {
                throw new TenantFailure('facility_configuration');
            }
        }
    }

    public static function validatePort(mixed $port): int
    {
        if ((! is_int($port) && (! is_string($port) || preg_match('/\A[0-9]+\z/D', $port) !== 1))
            || (int) $port < 1 || (int) $port > 65535) {
            throw new TenantFailure('facility_configuration');
        }

        return (int) $port;
    }

    private static function failConfiguration(bool $asTenantFailure): never
    {
        if ($asTenantFailure) {
            throw new TenantFailure('facility_configuration');
        }

        throw new InvalidArgumentException('facility_configuration');
    }
}
