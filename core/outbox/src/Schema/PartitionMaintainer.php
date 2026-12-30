<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Schema;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Database\TransactionState;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;

/**
 * Daily range-partition pre-creator and non-blocking `DETACH PARTITION CONCURRENTLY`
 * maintainer with guaranteed session timeout save/restore (Bug #18, S09).
 */
final readonly class PartitionMaintainer
{
    /**
     * Generates deterministic daily range partition DDL for `[anchor - daysBefore .. anchor + daysAhead]` UTC.
     * Never emits a DEFAULT catch-all partition.
     */
    public function buildDailyPartitionsSql(
        OutboxSchemaConfig|string $schemaOrConfig,
        ?DateTimeImmutable $anchorUtc = null,
        int $daysBefore = 3,
        int $daysAhead = 7,
        ?string $ownerRole = null,
    ): string {
        $schema = $schemaOrConfig instanceof OutboxSchemaConfig ? $schemaOrConfig->schema : $schemaOrConfig;
        OutboxSchemaConfig::assertIdentifier($schema, 'schema');
        if ($ownerRole !== null) {
            OutboxSchemaConfig::assertIdentifier($ownerRole, 'ownerRole');
        }

        if ($daysBefore < 0 || $daysAhead < 0 || ($daysBefore + $daysAhead) > 90) {
            throw new InvalidArgumentException('Daily partition pre-creation range is out of bounds.');
        }

        $utc = ($anchorUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->setTime(0, 0, 0);

        $qSchema = OutboxSchemaConfig::quoteIdentifier($schema);
        $chunks = [];
        for ($offset = -$daysBefore; $offset <= $daysAhead; $offset++) {
            $start = $utc->modify(sprintf('%+d days', $offset));
            $end = $start->modify('+1 day');
            $suffix = $start->format('Y_m_d');
            $fromLit = $start->format('Y-m-d 00:00:00+00');
            $toLit = $end->format('Y-m-d 00:00:00+00');

            foreach (['events', 'deliveries'] as $parent) {
                $part = "{$parent}_p{$suffix}";
                $qParent = OutboxSchemaConfig::quoteIdentifier($parent);
                $qPart = OutboxSchemaConfig::quoteIdentifier($part);
                $chunks[] = <<<SQL
CREATE TABLE IF NOT EXISTS {$qSchema}.{$qPart}
    PARTITION OF {$qSchema}.{$qParent}
    FOR VALUES FROM ('{$fromLit}') TO ('{$toLit}')
    WITH (
        fillfactor = 70,
        autovacuum_vacuum_scale_factor = 0.02,
        autovacuum_vacuum_threshold = 200,
        autovacuum_vacuum_cost_limit = 2000,
        autovacuum_vacuum_cost_delay = 2
    );
SQL;
                if ($ownerRole !== null) {
                    $qOwner = OutboxSchemaConfig::quoteIdentifier($ownerRole);
                    $chunks[] = "ALTER TABLE {$qSchema}.{$qPart} OWNER TO {$qOwner};";
                }
            }
        }

        return implode("\n", $chunks)."\n";
    }

    /**
     * Ensures daily range partitions exist for `[anchor - daysBefore .. anchor + daysAhead]` UTC.
     *
     * @return list<string> Created or verified partition relation names
     */
    public function ensureDailyPartitions(
        ConnectionInterface $db,
        DateTimeImmutable $anchorUtc,
        int $daysBefore = 1,
        int $daysAhead = 7,
        string $schema = 'integration',
        ?string $ownerRole = null,
    ): array {
        OutboxSchemaConfig::assertIdentifier($schema, 'schema');
        if ($ownerRole !== null) {
            OutboxSchemaConfig::assertIdentifier($ownerRole, 'ownerRole');
        }

        $utc = $anchorUtc->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0, 0);
        $sql = $this->buildDailyPartitionsSql($schema, $utc, $daysBefore, $daysAhead, $ownerRole);
        if ($sql !== '') {
            /** @phpstan-ignore argument.type */
            $db->unprepared($sql);
        }

        $names = [];
        for ($offset = -$daysBefore; $offset <= $daysAhead; $offset++) {
            $day = $utc->modify(sprintf('%+d days', $offset));
            $suffix = $day->format('Y_m_d');
            $names[] = "events_p{$suffix}";
            $names[] = "deliveries_p{$suffix}";
        }

        return $names;
    }

    /**
     * Detaches a daily partition non-blockingly outside any database transaction,
     * saving and restoring session `lock_timeout` and `statement_timeout` in `finally`.
     */
    public function detachPartitionConcurrently(
        ConnectionInterface $db,
        string $parentTable,
        string $partitionName,
        string $schema = 'integration',
        bool $dropAfterDetach = false,
    ): void {
        if (TransactionState::isOpen($db)) {
            throw new LogicException('DETACH PARTITION CONCURRENTLY must execute outside any database transaction.');
        }

        OutboxSchemaConfig::assertIdentifier($schema, 'schema');
        OutboxSchemaConfig::assertIdentifier($parentTable, 'parentTable');
        OutboxSchemaConfig::assertIdentifier($partitionName, 'partitionName');

        $qSchema = OutboxSchemaConfig::quoteIdentifier($schema);
        $qParent = OutboxSchemaConfig::quoteIdentifier($parentTable);
        $qPart = OutboxSchemaConfig::quoteIdentifier($partitionName);

        $previous = $db->selectOne(
            "SELECT pg_catalog.current_setting('lock_timeout') AS lock_to, pg_catalog.current_setting('statement_timeout') AS stmt_to",
            [],
            false,
        );
        $prevData = is_array($previous) ? $previous : ($previous instanceof stdClass ? get_object_vars($previous) : []);
        $prevLock = is_string($prevData['lock_to'] ?? null) ? $prevData['lock_to'] : null;
        $prevStmt = is_string($prevData['stmt_to'] ?? null) ? $prevData['stmt_to'] : null;

        $failed = false;
        try {
            $db->unprepared("SET lock_timeout = '2s'; SET statement_timeout = '60s';");
            $detachSql = "ALTER TABLE {$qSchema}.{$qParent} DETACH PARTITION {$qSchema}.{$qPart} CONCURRENTLY;";
            /** @phpstan-ignore argument.type */
            $db->unprepared($detachSql);

            if ($dropAfterDetach) {
                $stillAttached = $db->selectOne(
                    'SELECT 1 AS attached FROM pg_catalog.pg_inherits i
                       JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
                       JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                      WHERE n.nspname = ? AND c.relname = ?',
                    [$schema, $partitionName],
                    false,
                );
                if ($stillAttached !== null) {
                    throw new LogicException(sprintf('Refusing to drop partition %s.%s because it is still attached.', $schema, $partitionName));
                }

                $dropSql = "DROP TABLE IF EXISTS {$qSchema}.{$qPart};";
                /** @phpstan-ignore argument.type */
                $db->unprepared($dropSql);
            }
        } catch (Throwable $e) {
            $failed = true;
            throw $e;
        } finally {
            try {
                if ($prevLock !== null && $prevStmt !== null) {
                    $db->selectOne(
                        "SELECT pg_catalog.set_config('lock_timeout', CAST(? AS text), false), pg_catalog.set_config('statement_timeout', CAST(? AS text), false)",
                        [$prevLock, $prevStmt],
                        false,
                    );
                } else {
                    $db->unprepared('RESET lock_timeout; RESET statement_timeout;');
                }
            } catch (Throwable $resetError) {
                if (! $failed) {
                    throw $resetError;
                }
            }
        }
    }

    /**
     * Detaches all daily partitions strictly older than `$cutoffDateUtc` (non-transactional).
     *
     * @return list<string>
     */
    public function detachExpiredPartitionsConcurrently(
        ConnectionInterface $db,
        DateTimeImmutable $cutoffDateUtc,
        string $schema = 'integration',
        bool $dropAfterDetach = false,
    ): array {
        if (TransactionState::isOpen($db)) {
            throw new LogicException('detachExpiredPartitionsConcurrently() must run outside any database transaction.');
        }

        OutboxSchemaConfig::assertIdentifier($schema, 'schema');
        $cutoffStr = $cutoffDateUtc->setTimezone(new DateTimeZone('UTC'))->format('Y_m_d');

        $rows = $db->select(
            "SELECT p.relname AS parent_name, c.relname AS part_name
               FROM pg_catalog.pg_inherits i
               JOIN pg_catalog.pg_class p ON p.oid = i.inhparent
               JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
               JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ?
                AND p.relname IN ('events', 'deliveries')
                AND c.relname ~ '^(events|deliveries)_p[0-9]{4}_[0-9]{2}_[0-9]{2}$'
              ORDER BY c.relname ASC",
            [$schema],
            false,
        );

        $detached = [];
        foreach ($rows as $row) {
            $parentRaw = is_array($row) ? ($row['parent_name'] ?? '') : ($row instanceof stdClass ? ($row->parent_name ?? '') : '');
            $partRaw = is_array($row) ? ($row['part_name'] ?? '') : ($row instanceof stdClass ? ($row->part_name ?? '') : '');
            $parent = is_string($parentRaw) ? $parentRaw : '';
            $part = is_string($partRaw) ? $partRaw : '';
            if ($parent === '' || $part === '') {
                continue;
            }
            $datePart = substr($part, -10);
            if ($datePart < $cutoffStr) {
                $this->detachPartitionConcurrently($db, $parent, $part, $schema, $dropAfterDetach);
                $detached[] = $part;
            }
        }

        return $detached;
    }
}
