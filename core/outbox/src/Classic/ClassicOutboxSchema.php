<?php

declare(strict_types=1);

namespace Flex\Outbox\Classic;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Generates and installs portable PostgreSQL 17+ DDL for classic-mode transactional outbox
 * (`sys_outbox_events` with ordering/lease/reaper/purge indexes and `sys_outbox_receipts`).
 */
final readonly class ClassicOutboxSchema
{
    public const string EVENTS_TABLE = 'sys_outbox_events';

    public const string RECEIPTS_TABLE = 'sys_outbox_receipts';

    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    public static function assertIdentifier(string $identifier, string $label): void
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid PostgreSQL {$label} identifier '{$identifier}'.");
        }
    }

    public static function quoteIdentifier(string $identifier): string
    {
        self::assertIdentifier($identifier, 'identifier');

        return '"'.str_replace('"', '""', $identifier).'"';
    }

    public function buildSql(?string $schema = null): string
    {
        $prefix = '';
        if ($schema !== null) {
            self::assertIdentifier($schema, 'schema');
            $prefix = self::quoteIdentifier($schema).'.';
        }

        $events = $prefix.self::EVENTS_TABLE;
        $receipts = $prefix.self::RECEIPTS_TABLE;

        return <<<SQL
CREATE TABLE IF NOT EXISTS {$events} (
    event_id         uuid PRIMARY KEY,
    seq              bigint GENERATED ALWAYS AS IDENTITY,
    installation_id  uuid NOT NULL,
    scope_type       varchar(32) COLLATE "C" NOT NULL,
    scope_id         varchar(64) COLLATE "C" NOT NULL,
    ordering_key     varchar(128) COLLATE "C" NOT NULL,
    event_type       varchar(128) COLLATE "C" NOT NULL,
    payload          jsonb NOT NULL,
    status           varchar(24) COLLATE "C" NOT NULL DEFAULT 'pending',
    attempts         integer NOT NULL DEFAULT 0,
    lease_owner      varchar(128) COLLATE "C",
    lease_expires_at timestamptz(6),
    available_at     timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    last_error       text,
    created_at       timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    processed_at     timestamptz(6),
    CONSTRAINT sys_outbox_events_status_ck CHECK ((status IN ('pending', 'processing', 'sent', 'failed')) IS TRUE),
    CONSTRAINT sys_outbox_events_attempts_ck CHECK ((attempts >= 0) IS TRUE)
);
CREATE INDEX IF NOT EXISTS sys_outbox_events_pending_ix ON {$events} (ordering_key, seq) WHERE status = 'pending';
CREATE INDEX IF NOT EXISTS sys_outbox_events_reaper_ix ON {$events} (lease_expires_at) WHERE status = 'processing';
CREATE INDEX IF NOT EXISTS sys_outbox_events_purge_ix ON {$events} (processed_at) WHERE status = 'sent';

CREATE TABLE IF NOT EXISTS {$receipts} (
    consumer    varchar(128) COLLATE "C" NOT NULL,
    event_id    uuid NOT NULL,
    received_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (consumer, event_id)
);
SQL;
    }

    public function install(ConnectionInterface $db, ?string $schema = null): void
    {
        $sql = $this->buildSql($schema);

        if ($db->transactionLevel() === 0) {
            $db->transaction(static function (ConnectionInterface $tx) use ($sql): void {
                /** @var literal-string $sql */
                $tx->unprepared($sql);
            });

            return;
        }

        /** @var literal-string $sql */
        $db->unprepared($sql);
    }
}
