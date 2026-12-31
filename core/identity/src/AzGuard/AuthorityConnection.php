<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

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
final class AuthorityConnection
{
    public const string NAME = 'authority';

    private const string AZGUARD_KEY = 'azguard.storages.default.connection';

    public static function register(Application $app, Repository $config): void
    {
        if ($config->get(self::AZGUARD_KEY) === null) {
            $source = self::source($config);
            if (($source['driver'] ?? null) === 'pgsql') {
                $config->set(['database.connections.'.self::NAME => $source, self::AZGUARD_KEY => self::NAME]);
            }
        }
        if ($config->get(self::AZGUARD_KEY) !== self::NAME) {
            return;
        }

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
