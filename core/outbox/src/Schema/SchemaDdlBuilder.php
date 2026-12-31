<?php

declare(strict_types=1);

namespace Flex\Outbox\Schema;

use DateTimeImmutable;

/**
 * Generates product-neutral PostgreSQL 17+ DDL for transactional outbox tables,
 * daily-partitioned events/deliveries (without DEFAULT catch-all partitions),
 * indexes, and parameterized CHECK constraints (S17-3, S17-6).
 */
final readonly class SchemaDdlBuilder
{
    public function buildTablesSql(OutboxSchemaConfig $config): string
    {
        $qSchema = $config->quotedSchema();
        $qScopeCol = $config->quotedScopeColumn();
        $originScopeSql = self::sqlStringList($config->allowedOriginScopeTypes);
        $effectStatusesSql = self::sqlStringList($config->custodyStates->allowedStatuses);
        $effectInitialSql = "'".$config->custodyStates->initialStatus."'";

        return <<<SQL
CREATE SCHEMA IF NOT EXISTS {$qSchema};

CREATE TABLE IF NOT EXISTS {$qSchema}.events (
    event_id uuid NOT NULL,
    event_type text NOT NULL CHECK (event_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*$'),
    schema_version integer NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
    occurred_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    producer_cell text NOT NULL CHECK (producer_cell ~ '^[a-z][a-z0-9-]{1,62}$'),
    routing_scope text NOT NULL CHECK (routing_scope IN ('intra_account', 'cross_plane')),
    account_id uuid NOT NULL,
    {$qScopeCol} uuid NULL,
    origin_scope_type text NOT NULL CHECK (origin_scope_type IN ({$originScopeSql})),
    origin_scope_id varchar(128) NOT NULL CHECK (origin_scope_id ~ '^[A-Za-z0-9:._-]{1,128}$'),
    actor_type text NOT NULL CHECK (actor_type IN ('human', 'system', 'ai_agent', 'anonymous')),
    actor_id uuid NULL,
    active_role_id uuid NULL,
    stream_key varchar(191) NOT NULL CHECK (pg_catalog.char_length(stream_key) BETWEEN 1 AND 191),
    stream_seq bigint NOT NULL CHECK (stream_seq >= 1),
    revision bigint NOT NULL DEFAULT 0 CHECK (revision >= 0),
    payload_jcs jsonb NOT NULL,
    payload_digest varchar(96) NOT NULL CHECK (payload_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    traceparent varchar(128) NULL CHECK (traceparent IS NULL OR traceparent ~ '^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$'),
    causation_id uuid NULL,
    correlation_id uuid NULL,
    headers_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    tx_id xid8 NOT NULL DEFAULT pg_catalog.pg_current_xact_id(),
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    published_at timestamptz(6) NULL,
    PRIMARY KEY (created_at, event_id),
    UNIQUE (created_at, stream_key, stream_seq),
    CHECK (
        actor_type <> 'anonymous'
        OR (actor_id IS NULL AND active_role_id IS NULL AND traceparent IS NULL AND causation_id IS NULL AND correlation_id IS NULL)
    ),
    CHECK (
        actor_type <> 'system'
        OR (actor_id IS NULL AND active_role_id IS NULL)
    ),
    CHECK (
        actor_type NOT IN ('human', 'ai_agent')
        OR (
            actor_id IS NOT NULL
            AND traceparent IS NOT NULL
            AND (routing_scope <> 'intra_account' OR active_role_id IS NOT NULL)
        )
    )
) PARTITION BY RANGE (created_at);

CREATE INDEX IF NOT EXISTS idx_integration_events_unpublished
    ON {$qSchema}.events (created_at ASC, tx_id ASC)
    WHERE published_at IS NULL;

CREATE TABLE IF NOT EXISTS {$qSchema}.deliveries (
    id uuid NOT NULL DEFAULT pg_catalog.gen_random_uuid(),
    event_id uuid NOT NULL,
    event_created_at timestamptz(6) NOT NULL,
    consumer_name text NOT NULL CHECK (pg_catalog.btrim(consumer_name) <> ''),
    stream_key varchar(191) NOT NULL CHECK (pg_catalog.char_length(stream_key) BETWEEN 1 AND 191),
    stream_seq bigint NOT NULL CHECK (stream_seq >= 1),
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'leased', 'acked', 'dead_letter')),
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    out_of_order_deferrals integer NOT NULL DEFAULT 0 CHECK (out_of_order_deferrals >= 0),
    lease_token uuid NULL,
    lease_expires_at timestamptz(6) NULL,
    lease_holder text NULL,
    available_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    acked_at timestamptz(6) NULL,
    dead_lettered_at timestamptz(6) NULL,
    last_error_code text NULL,
    last_error_detail text NULL,
    dlq_reason text NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (created_at, id),
    UNIQUE (created_at, consumer_name, event_id)
) PARTITION BY RANGE (created_at);

ALTER TABLE {$qSchema}.deliveries
    ADD COLUMN IF NOT EXISTS worker_lease_key text,
    ADD COLUMN IF NOT EXISTS worker_fencing_token bigint;

CREATE INDEX IF NOT EXISTS idx_integration_deliveries_pending
    ON {$qSchema}.deliveries (consumer_name, available_at ASC, stream_seq ASC)
    WHERE state = 'pending';

CREATE INDEX IF NOT EXISTS idx_integration_deliveries_leased
    ON {$qSchema}.deliveries (consumer_name, lease_expires_at ASC)
    WHERE state = 'leased';

CREATE INDEX IF NOT EXISTS idx_integration_deliveries_stream_active
    ON {$qSchema}.deliveries (consumer_name, stream_key, stream_seq ASC)
    WHERE state IN ('pending', 'leased');

CREATE TABLE IF NOT EXISTS {$qSchema}.consumer_stream_cursors (
    consumer_name text NOT NULL,
    stream_key varchar(191) NOT NULL,
    last_acked_seq bigint NOT NULL DEFAULT 0 CHECK (last_acked_seq >= 0),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (consumer_name, stream_key)
);

CREATE TABLE IF NOT EXISTS {$qSchema}.worker_leases (
    lease_key text PRIMARY KEY,
    holder_id text NOT NULL CHECK (pg_catalog.btrim(holder_id) <> ''),
    fencing_token bigint NOT NULL DEFAULT 1 CHECK (fencing_token >= 1),
    lease_version bigint GENERATED ALWAYS AS (fencing_token) STORED,
    lease_token uuid NOT NULL DEFAULT pg_catalog.gen_random_uuid(),
    expires_at timestamptz(6) NOT NULL,
    acquired_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    renewed_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp()
);

CREATE INDEX IF NOT EXISTS idx_integration_worker_leases_expires_at
    ON {$qSchema}.worker_leases (expires_at ASC);

CREATE TABLE IF NOT EXISTS {$qSchema}.carrier_outbox (
    event_id uuid PRIMARY KEY,
    tx_id xid8 NOT NULL DEFAULT pg_catalog.pg_current_xact_id(),
    producer_cell text NOT NULL CHECK (producer_cell ~ '^[a-z][a-z0-9-]{1,62}$'),
    routing_scope text NOT NULL CHECK (routing_scope IN ('intra_account', 'cross_plane')),
    event_type text NOT NULL CHECK (event_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*$'),
    schema_version integer NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
    occurred_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    account_id uuid NOT NULL,
    {$qScopeCol} uuid NULL,
    origin_scope_type text NOT NULL CHECK (origin_scope_type IN ({$originScopeSql})),
    origin_scope_id varchar(128) NOT NULL,
    actor_type text NOT NULL CHECK (actor_type IN ('human', 'system', 'ai_agent', 'anonymous')),
    actor_id uuid NULL,
    active_role_id uuid NULL,
    stream_key varchar(191) NOT NULL,
    stream_seq bigint NOT NULL CHECK (stream_seq >= 1),
    revision bigint NOT NULL DEFAULT 0 CHECK (revision >= 0),
    headers_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    payload_jcs jsonb NOT NULL,
    payload_digest varchar(96) NOT NULL CHECK (payload_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    traceparent varchar(128) NULL,
    causation_id uuid NULL,
    correlation_id uuid NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    published_at timestamptz(6) NULL
) WITH (fillfactor = 75);

CREATE INDEX IF NOT EXISTS idx_integration_carrier_outbox_pending
    ON {$qSchema}.carrier_outbox (tx_id ASC, created_at ASC)
    WHERE published_at IS NULL;

CREATE TABLE IF NOT EXISTS {$qSchema}.carrier_inbox (
    consumer_name text NOT NULL,
    event_id uuid NOT NULL,
    stream_key varchar(191) NULL,
    stream_seq bigint NULL,
    processed_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (consumer_name, event_id)
);

CREATE TABLE IF NOT EXISTS {$qSchema}.integration_intents (
    id uuid PRIMARY KEY,
    account_id uuid NOT NULL,
    scope_id uuid NULL,
    intent_kind text NOT NULL CHECK (pg_catalog.btrim(intent_kind) <> ''),
    idempotency_key varchar(128) NOT NULL,
    operation_id uuid NOT NULL UNIQUE,
    effect_id uuid NOT NULL UNIQUE,
    input_digest varchar(96) NOT NULL CHECK (input_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    payload_jcs jsonb NOT NULL,
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'submitting', 'completed', 'published', 'uncertain', 'superseded', 'expired_stale', 'dead_letter', 'failed')),
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    lease_epoch bigint NOT NULL DEFAULT 0 CHECK (lease_epoch >= 0),
    lease_token uuid NULL,
    lease_expires_at timestamptz(6) NULL,
    available_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    expires_at timestamptz(6) NULL,
    remote_replayed boolean NULL,
    remote_receipt_json jsonb NULL,
    last_error_code text NULL,
    last_error_redacted text NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    UNIQUE (account_id, idempotency_key)
) WITH (fillfactor = 70);

CREATE INDEX IF NOT EXISTS idx_integration_intents_claim
    ON {$qSchema}.integration_intents (state, available_at, lease_expires_at);

CREATE INDEX IF NOT EXISTS idx_integration_intents_pending
    ON {$qSchema}.integration_intents (available_at ASC)
    WHERE state = 'pending';

CREATE INDEX IF NOT EXISTS idx_integration_intents_submitting
    ON {$qSchema}.integration_intents (lease_expires_at ASC)
    WHERE state = 'submitting';

CREATE INDEX IF NOT EXISTS idx_integration_intents_uncertain
    ON {$qSchema}.integration_intents (available_at ASC, created_at ASC)
    WHERE state = 'uncertain';

CREATE TABLE IF NOT EXISTS {$qSchema}.carrier_audit (
    id uuid PRIMARY KEY DEFAULT pg_catalog.gen_random_uuid(),
    action text NOT NULL CHECK (pg_catalog.btrim(action) <> ''),
    operator_id uuid NULL,
    target_ids uuid[] NOT NULL DEFAULT '{}'::uuid[],
    reason text NOT NULL,
    metadata_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp()
);

CREATE TABLE IF NOT EXISTS {$qSchema}.effects (
    id uuid PRIMARY KEY,
    account_id uuid NOT NULL,
    scope_id uuid NULL,
    effect_kind text NOT NULL CHECK (pg_catalog.btrim(effect_kind) <> ''),
    idempotency_key varchar(128) NOT NULL,
    operation_id uuid NOT NULL UNIQUE,
    input_digest varchar(96) NOT NULL CHECK (input_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    status text NOT NULL DEFAULT {$effectInitialSql} CHECK (status IN ({$effectStatusesSql})),
    remote_replayed boolean NOT NULL DEFAULT false,
    remote_status smallint NULL,
    result_json jsonb NULL,
    error_code text NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    completed_at timestamptz(6) NULL,
    UNIQUE (account_id, effect_kind, idempotency_key)
) WITH (fillfactor = 75);
SQL;
    }

    /**
     * Builds the full deterministic installation script: tables, partitions, routines, and grants.
     */
    public function buildInstallSql(
        OutboxSchemaConfig $config,
        OutboxRoleMap $roleMap,
        ?DateTimeImmutable $anchorUtc = null,
        int $daysBefore = 3,
        int $daysAhead = 7,
    ): string {
        $maintainer = new PartitionMaintainer;
        $routines = new RoutineDdlBuilder;
        $grants = new GrantDdlBuilder;

        $tablesSql = $this->buildTablesSql($config);
        $partitionSql = $maintainer->buildDailyPartitionsSql($config, $anchorUtc, $daysBefore, $daysAhead, $roleMap->ownerRole);
        $routinesSql = $routines->buildRoutinesSql($config, $roleMap);
        $grantsSql = $grants->buildOwnershipAndGrantsSql($config, $roleMap);

        return implode("\n\n", [$tablesSql, $partitionSql, $routinesSql, $grantsSql])."\n";
    }

    /**
     * @param  non-empty-list<string>  $values
     */
    private static function sqlStringList(array $values): string
    {
        return implode(', ', array_map(static fn (string $v): string => "'".$v."'", $values));
    }
}
