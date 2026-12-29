<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Packman\Attributes\Internal;
use RuntimeException;
use Throwable;

/** @internal Runs cluster management work against a direct target connection or reuses the catalog connection when identical. */
#[Internal]
final class TargetConnectionRunner
{
    /**
     * @template T
     *
     * @param  array<string, mixed>  $route
     * @param  Closure(Connection): T  $work
     * @param  (Closure(array<string, mixed>, string): Connection)|null  $connectionFactory
     * @param  (Closure(string): Throwable)|null  $onInvalid
     * @return T
     */
    public static function run(
        Connection $catalog,
        array $route,
        string $connectionName,
        Closure $work,
        ?Closure $connectionFactory = null,
        ?Closure $onInvalid = null,
        ?int $connectTimeoutSeconds = null,
        ?int $lockTimeoutMs = null,
        ?int $statementTimeoutMs = null,
    ): mixed {
        $catalogConfig = DbRow::configMap($catalog);
        $normalized = PostgresRoute::withConnectionDefaults($route, $catalogConfig);
        $fail = $onInvalid ?? static fn (string $message): RuntimeException => new RuntimeException($message);

        if (! PostgresRoute::isDirect($normalized)) {
            throw $fail('Cluster management route must be direct.');
        }

        if (PostgresRoute::sameEndpoint($normalized, $catalogConfig, matchDatabase: true, matchUsername: true)) {
            return SessionTimeouts::runOnConnection(
                $catalog,
                $lockTimeoutMs,
                $statementTimeoutMs,
                $work,
                restore: true,
            );
        }

        $normalized = SessionTimeouts::withConnectTimeout($normalized, $connectTimeoutSeconds);
        $target = $connectionFactory !== null
            ? $connectionFactory($normalized, $connectionName)
            : new ConnectionFactory(new Container)->make($normalized, $connectionName);

        try {
            if ($target->transactionLevel() !== 0) {
                throw $fail('Cluster management operation must run outside a transaction.');
            }

            return SessionTimeouts::runOnConnection(
                $target,
                $lockTimeoutMs,
                $statementTimeoutMs,
                $work,
                restore: false,
            );
        } finally {
            $target->disconnect();
        }
    }
}
