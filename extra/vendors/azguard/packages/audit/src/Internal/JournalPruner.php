<?php

declare(strict_types=1);

namespace AzGuard\Audit\Internal;

use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Contracts\Storage\TransactionContextInitializer;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Storage\StorageDescriptor;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Packman\Attributes\Internal;

/**
 * @internal Journal retention: deletes the `audit_log` rows of one panel that occurred before a cut-off.
 *
 * Each batch selects up to `BATCH` ids (`panel = ? AND occurred_at < ?`, by `occurred_at, id`) and deletes `WHERE id IN (…)` in one
 * short transaction of its own on the connection of the storage, until a batch finds nothing. The journal is not
 * authority: pruning takes no panel lock, opens no storage mutation, moves no revision and publishes no event, so it
 * never waits for a write and a write never waits for it beyond the rows of one batch. A row at or after the cut-off
 * is never selected, also while new rows are journaled. A deadlock or serialization failure retries only its batch,
 * up to `RETRIES` times.
 */
#[Internal]
final class JournalPruner
{
    public const int BATCH = 1000;

    public const int RETRIES = 3;

    /** SQLSTATE of a serialization failure (MySQL and MariaDB report a deadlock with it) and of a PostgreSQL deadlock. */
    private const array RETRIED_STATES = ['40001', '40P01'];

    /** MySQL and MariaDB driver code of a deadlock. */
    private const int MYSQL_DEADLOCK = 1213;

    /**
     * Returns the number of rows deleted.
     *
     * @throws QueryException when a batch still fails after `RETRIES` retries, or fails otherwise
     */
    public static function prune(string $panel, StorageDescriptor $storage, DateTimeImmutable $before, ?TenantRef $tenant = null): int
    {
        $connection = app(DatabaseManager::class)->connection($storage->connection);
        $initializer = app(AzGuardOptions::class)->storageTransactionInitializers()[$storage->id] ?? null;
        $table = $storage->prefix.AuditSchema::TABLE;
        $cutoff = $before->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $tenantKey = $tenant?->key();
        $removed = 0;

        do {
            [$selected, $deleted] = self::batch($connection, $table, $panel, $cutoff, $initializer, $tenantKey);
            $removed += $deleted;
        } while ($selected > 0);

        return $removed;
    }

    /**
     * @param  class-string|null  $initializer
     * @return array{int, int} rows selected and rows deleted by one batch
     */
    private static function batch(Connection $connection, string $table, string $panel, string $cutoff, ?string $initializer, ?string $tenantKey = null): array
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $connection->transaction(static function () use ($connection, $table, $panel, $cutoff, $initializer, $tenantKey): array {
                    if ($initializer !== null) {
                        $context = app($initializer);

                        if (! $context instanceof TransactionContextInitializer) {
                            throw new InvalidConfigurationException(
                                'azguard.storages.*.transaction_initializer must implement '.TransactionContextInitializer::class.', got '.get_debug_type($context).'.',
                            );
                        }

                        $context->initialize($connection, $panel);
                    }

                    $query = $connection->table($table)->where('panel', $panel)->where('occurred_at', '<', $cutoff);

                    if ($tenantKey !== null) {
                        $query->where('tenant_key', $tenantKey);
                    }

                    $ids = $query->orderBy('occurred_at')->orderBy('id')->limit(self::BATCH)->pluck('id')->all();

                    return [count($ids), $ids === [] ? 0 : $connection->table($table)->whereIn('id', $ids)->delete()];
                });
            } catch (QueryException $error) {
                if ($attempt >= self::RETRIES || ! self::retried($error)) {
                    throw $error;
                }
            }
        }
    }

    private static function retried(QueryException $error): bool
    {
        $info = $error->errorInfo ?? [];
        $state = $info[0] ?? $error->getCode();
        $code = $info[1] ?? null;

        return (is_string($state) && in_array($state, self::RETRIED_STATES, true))
            || ((is_int($code) || is_string($code)) && (int) $code === self::MYSQL_DEADLOCK);
    }
}
