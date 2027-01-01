<?php

declare(strict_types=1);

namespace Flex\Kernel\Database;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Enforces the 4-factor conjunctive ownership predicate plus explicit confirmation
 * before allowing destructive migration down() execution.
 */
final class MigrationDownGuard
{
    private const string SIM_DB_PATTERN = '/^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$/';

    private static ?MigrationDownGuardConfig $defaultConfig = null;

    public static function configureDefault(?MigrationDownGuardConfig $config): void
    {
        self::$defaultConfig = $config;
    }

    /**
     * @param  (callable(string): ?string)|null  $envResolver
     * @param  (callable(string, mixed=): mixed)|null  $configResolver
     *
     * @throws UnsafeMigrationDownException
     */
    public static function assertAllowed(
        string $connection,
        ?MigrationDownGuardConfig $config = null,
        ?ConnectionInterface $dbConnection = null,
        ?callable $envResolver = null,
        ?callable $configResolver = null,
    ): void {
        $envGet = $envResolver ?? self::defaultEnvResolver();
        $cfgGet = $configResolver ?? self::defaultConfigResolver();
        $target = "database.connections.{$connection}";
        $policy = $cfgGet("{$target}.migration_down_guard");
        if ($policy !== null) {
            self::assertConfiguredTarget($connection, $policy, $dbConnection, $cfgGet, $envGet);

            return;
        }

        $cfg = $config ?? self::$defaultConfig ?? self::resolveDefaultConfig($cfgGet);

        $appEnv = (string) ($cfgGet('app.env') ?? $envGet('APP_ENV') ?? '');
        $host = (string) ($cfgGet("database.connections.{$connection}.host") ?? '');
        $db = (string) ($cfgGet("database.connections.{$connection}.database") ?? '');

        if ($db === '' && $dbConnection !== null) {
            $db = $dbConnection->getDatabaseName();
        }

        $rawAllowHosts = $envGet($cfg->allowedHostsEnvVar);
        $allowHosts = $rawAllowHosts !== null && trim($rawAllowHosts) !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $rawAllowHosts)), static fn (string $host): bool => $host !== ''))
            : $cfg->defaultAllowedHosts;

        $runId = trim($envGet($cfg->runIdEnvVar) ?? '');
        $confirmDb = $envGet($cfg->confirmDbEnvVar) ?? '';

        // Factor 1: strictly APP_ENV === 'testing'
        $okEnv = ($appEnv === 'testing');

        // Factor 2: canonical disposable sim or run-scoped test DB naming
        $okDb = $db !== '' && (
            preg_match(self::SIM_DB_PATTERN, $db) === 1
            || ($runId !== '' && str_starts_with($db, $cfg->prefix.'_test_'.$runId.'_'))
            || self::matchesExtraPattern($db, $cfg->extraDbNamePatterns)
        );

        // Factor 3: live ownership comment on the migration's current write database
        $resolvedDb = $dbConnection ?? self::resolveLaravelConnection($connection);
        $okDirect = ! (bool) $cfgGet("database.connections.{$connection}.url")
            && ! (bool) $cfgGet("database.connections.{$connection}.write")
            && ! (bool) $cfgGet("database.connections.{$connection}.read")
            && $resolvedDb !== null
            && self::isDirectTarget($resolvedDb, $host, $db);
        $okComment = $runId !== '' && $okDirect && self::verifyDbOwnershipComment(
            $resolvedDb,
            $cfg->prefix,
            $runId,
            $db,
        );

        // Factor 4: target DB host explicitly present in allowed test host list
        $okHost = $host !== '' && in_array($host, $allowHosts, true);

        // Explicit per-entrypoint confirmation matching exact target DB name
        $okConfirm = $db !== '' && $confirmDb !== '' && hash_equals($db, $confirmDb);

        if (! ($okEnv && $okDb && $okComment && $okHost && $okConfirm)) {
            throw new UnsafeMigrationDownException(sprintf(
                '4-factor MigrationDownGuard refused down() on [%s@%s/%s].',
                $appEnv,
                $host,
                $db,
            ), 99);
        }
    }

    /**
     * @param  callable(string, mixed=): mixed  $config
     * @param  callable(string): ?string  $env
     */
    private static function assertConfiguredTarget(
        string $connection,
        mixed $policy,
        ?ConnectionInterface $db,
        callable $config,
        callable $env,
    ): void {
        $policy = is_array($policy) ? $policy : [];
        $key = "database.connections.{$connection}";
        $host = $config("{$key}.host");
        $database = $config("{$key}.database");
        $environment = $config('app.env');
        $hostAllowlistKey = $policy['host_allowlist_config'] ?? null;
        $hosts = is_string($hostAllowlistKey)
            ? $config($hostAllowlistKey, $policy['host_allowlist'] ?? null)
            : ($policy['host_allowlist'] ?? null);
        $environments = $policy['environments'] ?? null;
        $patterns = $policy['database_patterns'] ?? null;
        $commentPrefix = $policy['comment_prefix'] ?? null;
        $confirmVariable = $policy['confirm_env'] ?? null;
        $confirmVal = is_string($confirmVariable) && $confirmVariable !== '' ? $env($confirmVariable) : null;

        if (is_string($environment) && is_array($environments) && in_array($environment, $environments, true)
            && is_string($host) && $host !== '' && is_array($hosts) && in_array($host, $hosts, true)
            && ! (bool) $config("{$key}.url") && ! (bool) $config("{$key}.write") && ! (bool) $config("{$key}.read")
            && is_string($database) && $database !== ''
            && is_array($patterns) && self::matchesExtraPattern($database, array_values($patterns))
            && is_string($confirmVal) && $confirmVal !== '' && hash_equals($database, $confirmVal)
            && is_string($commentPrefix) && $commentPrefix !== '') {
            $db ??= self::resolveLaravelConnection($connection);
            if ($db !== null && self::isDirectTarget($db, $host, $database)) {
                $liveComment = self::liveOwnershipComment($db, $database);
                if ($liveComment !== null && str_starts_with($liveComment, $commentPrefix)
                    && trim(substr($liveComment, strlen($commentPrefix))) !== '') {
                    return;
                }
            }
        }

        throw new UnsafeMigrationDownException("MigrationDownGuard refused down() on connection [{$connection}].", 99);
    }

    private static function isDirectTarget(ConnectionInterface $db, string $host, string $database): bool
    {
        return $db->getDatabaseName() === $database && (
            ! ($db instanceof Connection) || (
                $db->getDriverName() === 'pgsql'
                && $db->getConfig('host') === $host
                && ! (bool) $db->getConfig('url')
                && ! (bool) $db->getConfig('write')
                && ! (bool) $db->getConfig('read')
            )
        );
    }

    /**
     * @param  list<mixed>  $patterns
     */
    private static function matchesExtraPattern(string $db, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (is_string($pattern) && preg_match($pattern, $db) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function verifyDbOwnershipComment(
        ConnectionInterface $dbConnection,
        string $prefix,
        string $runId,
        string $expectedDb,
    ): bool {
        $comment = self::liveOwnershipComment($dbConnection, $expectedDb);
        if ($comment === null) {
            return false;
        }

        [$marker, $ownership] = array_pad(explode(':', $comment, 2), 2, '');
        $commentRunId = match ($marker) {
            $prefix.'-test-run' => explode(':', $ownership, 2)[0],
            $prefix.'_test_run' => explode(';', $ownership, 2)[0],
            default => '',
        };

        return hash_equals($runId, $commentRunId);
    }

    private static function liveOwnershipComment(ConnectionInterface $dbConnection, string $expectedDb): ?string
    {
        try {
            $row = $dbConnection->selectOne(
                <<<'SQL'
                    SELECT datname AS database_name,
                           pg_catalog.shobj_description(oid, 'pg_database') AS comment
                      FROM pg_catalog.pg_database
                     WHERE datname = pg_catalog.current_database()
                    SQL,
                [],
                false,
            );
        } catch (Throwable) {
            return null;
        }

        $result = (array) $row;
        $comment = $result['comment'] ?? null;

        return ($result['database_name'] ?? null) === $expectedDb && is_string($comment) ? $comment : null;
    }

    /**
     * @param  callable(string, mixed=): mixed  $cfgGet
     */
    private static function resolveDefaultConfig(callable $cfgGet): MigrationDownGuardConfig
    {
        $prefix = $cfgGet('app.guard_prefix');
        $runIdEnv = $cfgGet('app.guard_run_id_env');
        $hostsEnv = $cfgGet('app.guard_allowed_hosts_env');
        $confirmEnv = $cfgGet('app.guard_confirm_db_env');

        return new MigrationDownGuardConfig(
            prefix: is_string($prefix) && $prefix !== '' ? $prefix : 'app',
            runIdEnvVar: is_string($runIdEnv) && $runIdEnv !== '' ? $runIdEnv : 'TEST_RUN_ID',
            allowedHostsEnvVar: is_string($hostsEnv) && $hostsEnv !== '' ? $hostsEnv : 'TEST_ALLOWED_DB_HOSTS',
            confirmDbEnvVar: is_string($confirmEnv) && $confirmEnv !== '' ? $confirmEnv : 'CONFIRM_DESTRUCTIVE_DB',
        );
    }

    private static function resolveLaravelConnection(string $connection): ?ConnectionInterface
    {
        $dbFacade = 'Illuminate\\Support\\Facades\\DB';
        if (! class_exists($dbFacade)) {
            return null;
        }

        try {
            return $dbFacade::connection($connection);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return callable(string): ?string
     */
    private static function defaultEnvResolver(): callable
    {
        return static function (string $key): ?string {
            if (array_key_exists($key, $_ENV) && is_scalar($_ENV[$key])) {
                return (string) $_ENV[$key];
            }

            $value = getenv($key);

            return $value === false ? null : $value;
        };
    }

    /**
     * @return callable(string, mixed=): mixed
     */
    private static function defaultConfigResolver(): callable
    {
        // A migration can also run outside Laravel. Without a repository the
        // live target checks still require every explicit ownership proof.
        $container = Container::getInstance();
        $repository = $container->bound(Repository::class) ? $container->make(Repository::class) : null;

        return static fn (string $key, mixed $default = null): mixed => $repository?->get($key, $default) ?? $default;
    }
}
