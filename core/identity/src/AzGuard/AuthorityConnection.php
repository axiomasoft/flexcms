<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

use AzGuard\Storage\Contracts\ConnectionResolverInterface;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * A second connection to the application database that only reads and writes grants.
 *
 * AzGuard denies every check made while its own connection has an open transaction, and staff operations
 * re-check permission inside theirs. Grants therefore need a connection that no operation opens a transaction on.
 */
final class AuthorityConnection implements ConnectionResolverInterface
{
    public const string NAME = 'authority';

    private const string STORAGE_KEY = 'azguard.storages.default';

    private ?string $migrating = null;

    public static function register(Application $app, Repository $config): void
    {
        if ($config->get(self::STORAGE_KEY.'.connection') !== null
            || $config->get(self::STORAGE_KEY.'.connection_resolver') !== null
            || (self::source($config)['driver'] ?? null) !== 'pgsql') {
            return;
        }
        $config->set([
            'database.connections.'.self::NAME => self::source($config),
            self::STORAGE_KEY.'.connection_resolver' => self::class,
        ]);
        $app->singleton(self::class);

        // Resolved on connect, so it follows credentials that are set after this provider registers.
        $extend = static function (DatabaseManager $db, Application $app): void {
            $db->extend(self::NAME, static fn (): Connection => $app->make('db.factory')->make(
                self::source($app->make(Repository::class)),
                self::NAME,
            ));
        };
        $app->afterResolving('db', $extend);
        if ($app->resolved('db')) {
            $extend($app->make('db'), $app);
        }
    }

    public function connectionName(): string
    {
        return $this->migrating ?? self::NAME;
    }

    /**
     * Runs schema work with grants on the connection being migrated, so that their tables are created in
     * the same transaction as every other table.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function migrating(string $connection, Closure $work): mixed
    {
        $this->migrating = $connection;
        try {
            return $work();
        } finally {
            $this->migrating = null;
        }
    }

    /** @return array<string, mixed> */
    private static function source(Repository $config): array
    {
        $default = $config->get('database.default');
        $source = is_string($default) ? $config->get('database.connections.'.$default) : null;
        $source ??= $config->get('database.connections.pgsql');

        if (! is_array($source)) {
            return [];
        }

        /** @var array<string, mixed> $source */
        return $source;
    }
}
