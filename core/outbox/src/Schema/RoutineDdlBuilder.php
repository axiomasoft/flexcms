<?php

declare(strict_types=1);

namespace Flex\Outbox\Schema;

/**
 * Generates product-neutral PostgreSQL 17+ SECURITY DEFINER routines for the outbox schema.
 *
 * Invariants enforced:
 * - S07: Every SECURITY DEFINER routine pins `search_path = pg_catalog, "<schema>", pg_temp`.
 * - Bug #14: `release_delivery_v1()` and the expired-lease sweep in `claim_deliveries_v1()` close
 *   `events.published_at` under a parent event row lock when no `pending`/`leased` deliveries remain.
 *   The sweep locks at most `v_safe_limit` rows in `lease_expires_at` order (`SKIP LOCKED`) so a claim
 *   cannot rewrite the whole expired backlog, then closes events in a later statement that sees those updates.
 * - Bug #15: `consumer_diagnostics_v1()` is `STABLE SECURITY DEFINER SET statement_timeout = '2s'`.
 * - Bug #16 + #13: `transition_intent_v1()` uses lock-then-clock CTE and preserves SQL `NULL`
 *   for `last_error_redacted`; `claim_intents_v1()` computes `is_expired` via PG `clock_timestamp()`.
 * - S17-3 / S17-4 / S17-6: Parameterized scope column, host roleToCellMap, and CustodyStateMap.
 */
final readonly class RoutineDdlBuilder
{
    public function buildRoutinesSql(OutboxSchemaConfig $config, OutboxRoleMap $roleMap): string
    {
        $qSchema = $config->quotedSchema();
        $qScopeCol = $config->quotedScopeColumn();
        $maxAttempts = $config->maxAttempts;
        $initialEffectStatus = "'".$config->custodyStates->initialStatus."'";
        $terminalSuccessList = implode(
            ', ',
            array_map(static fn (string $s): string => "'".$s."'", $config->custodyStates->terminalSuccessStatuses),
        );
        $caseBranches = self::buildSessionUserCaseSql($roleMap->roleToCellMap);

        // Lock both rows before testing expiration so a wait on a row lock cannot extend the lease.
        $lockSettlementSql = <<<SQL
WITH settlement_lease AS MATERIALIZED (
        SELECT d.created_at, d.id, d.lease_expires_at, wl.expires_at AS worker_expires_at
          FROM {$qSchema}.deliveries d
          JOIN {$qSchema}.worker_leases wl
            ON wl.lease_key = d.worker_lease_key
           AND wl.fencing_token = d.worker_fencing_token
           AND wl.holder_id = d.lease_holder
         WHERE d.created_at = p_created_at
           AND d.id = p_delivery_id
           AND d.state = 'leased'
           AND d.lease_token = p_lease_token
           AND d.worker_lease_key = p_lease_key
           AND d.worker_fencing_token = p_fencing_token
           FOR UPDATE OF d FOR SHARE OF wl
    )
SQL;

        return <<<SQL
DROP FUNCTION IF EXISTS {$qSchema}.publish_event_v1(uuid, text, text, text, text, bigint, uuid, uuid, text, text, text, uuid, uuid, bigint, jsonb, varchar, varchar, uuid, uuid, timestamptz, jsonb, text[], integer);

CREATE OR REPLACE FUNCTION {$qSchema}.publish_event_v1(
    p_event_id uuid,
    p_producer_cell text,
    p_routing_scope text,
    p_event_type text,
    p_stream_key text,
    p_stream_seq bigint,
    p_account_id uuid,
    p_scope_id uuid,
    p_origin_scope_type text,
    p_origin_scope_id text,
    p_actor_type text,
    p_actor_id uuid,
    p_active_role_id uuid,
    p_revision bigint,
    p_payload_jcs jsonb,
    p_payload_digest varchar(96),
    p_traceparent varchar(128) DEFAULT NULL,
    p_causation_id uuid DEFAULT NULL,
    p_correlation_id uuid DEFAULT NULL,
    p_occurred_at timestamptz(6) DEFAULT NULL,
    p_headers_json jsonb DEFAULT '{}'::jsonb,
    p_consumers text[] DEFAULT NULL,
    p_schema_version integer DEFAULT 1
) RETURNS timestamptz(6)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_allowed_cell text;
    v_created_at timestamptz(6);
    v_consumer text;
    v_inserted_deliveries boolean := false;
BEGIN
    v_allowed_cell := CASE session_user
{$caseBranches}
        ELSE NULL
    END;

    IF v_allowed_cell IS NULL OR p_producer_cell IS DISTINCT FROM v_allowed_cell THEN
        RAISE EXCEPTION 'Unauthorized producer_cell "%" for session_user "%"',
            COALESCE(p_producer_cell, '<null>'), session_user
            USING ERRCODE = '42501';
    END IF;

    v_created_at := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.events (
        event_id, event_type, schema_version, occurred_at, producer_cell, routing_scope,
        account_id, {$qScopeCol}, origin_scope_type, origin_scope_id,
        actor_type, actor_id, active_role_id, stream_key, stream_seq, revision,
        payload_jcs, payload_digest, traceparent, causation_id, correlation_id,
        headers_json, created_at
    ) VALUES (
        p_event_id, p_event_type, GREATEST(1, COALESCE(p_schema_version, 1)), COALESCE(p_occurred_at, v_created_at), v_allowed_cell, p_routing_scope,
        p_account_id, p_scope_id, p_origin_scope_type, p_origin_scope_id,
        p_actor_type, p_actor_id, p_active_role_id, p_stream_key, p_stream_seq, p_revision,
        p_payload_jcs, p_payload_digest, p_traceparent, p_causation_id, p_correlation_id,
        COALESCE(p_headers_json, '{}'::jsonb), v_created_at
    );

    IF p_consumers IS NOT NULL AND pg_catalog.cardinality(p_consumers) > 0 THEN
        FOR v_consumer IN
            SELECT DISTINCT pg_catalog.btrim(c)
              FROM pg_catalog.unnest(p_consumers) AS c
             WHERE pg_catalog.btrim(COALESCE(c, '')) <> ''
        LOOP
            INSERT INTO {$qSchema}.deliveries (
                event_id, event_created_at, consumer_name, stream_key, stream_seq,
                state, available_at, created_at, updated_at
            ) VALUES (
                p_event_id, v_created_at, v_consumer, p_stream_key, p_stream_seq,
                'pending', v_created_at, v_created_at, v_created_at
            )
            ON CONFLICT (created_at, consumer_name, event_id) DO NOTHING;
            v_inserted_deliveries := true;
        END LOOP;
    END IF;

    IF NOT v_inserted_deliveries THEN
        UPDATE {$qSchema}.events
           SET published_at = v_created_at
         WHERE created_at = v_created_at
           AND event_id = p_event_id
           AND published_at IS NULL;
    END IF;

    RETURN v_created_at;
END;
\$\$;

DROP FUNCTION IF EXISTS {$qSchema}.enqueue_outbox_v1(uuid, text, text, text, text, bigint, uuid, uuid, text, text, text, uuid, uuid, bigint, jsonb, varchar, varchar, uuid, uuid, timestamptz, jsonb, integer);

CREATE OR REPLACE FUNCTION {$qSchema}.enqueue_outbox_v1(
    p_event_id uuid,
    p_producer_cell text,
    p_routing_scope text,
    p_event_type text,
    p_stream_key text,
    p_stream_seq bigint,
    p_account_id uuid,
    p_scope_id uuid,
    p_origin_scope_type text,
    p_origin_scope_id text,
    p_actor_type text,
    p_actor_id uuid,
    p_active_role_id uuid,
    p_revision bigint,
    p_payload_jcs jsonb,
    p_payload_digest varchar(96),
    p_traceparent varchar(128) DEFAULT NULL,
    p_causation_id uuid DEFAULT NULL,
    p_correlation_id uuid DEFAULT NULL,
    p_occurred_at timestamptz(6) DEFAULT NULL,
    p_headers_json jsonb DEFAULT '{}'::jsonb,
    p_schema_version integer DEFAULT 1
) RETURNS uuid
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_allowed_cell text;
    v_now timestamptz(6);
BEGIN
    v_allowed_cell := CASE session_user
{$caseBranches}
        ELSE NULL
    END;

    IF v_allowed_cell IS NULL OR p_producer_cell IS DISTINCT FROM v_allowed_cell THEN
        RAISE EXCEPTION 'Unauthorized producer_cell "%" for session_user "%"',
            COALESCE(p_producer_cell, '<null>'), session_user
            USING ERRCODE = '42501';
    END IF;

    v_now := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.carrier_outbox (
        event_id, producer_cell, routing_scope, event_type, schema_version, occurred_at,
        account_id, {$qScopeCol}, origin_scope_type, origin_scope_id,
        actor_type, actor_id, active_role_id, stream_key, stream_seq, revision,
        headers_json, payload_jcs, payload_digest, traceparent, causation_id, correlation_id,
        created_at
    ) VALUES (
        p_event_id, v_allowed_cell, p_routing_scope, p_event_type, GREATEST(1, COALESCE(p_schema_version, 1)), COALESCE(p_occurred_at, v_now),
        p_account_id, p_scope_id, p_origin_scope_type, p_origin_scope_id,
        p_actor_type, p_actor_id, p_active_role_id, p_stream_key, p_stream_seq, p_revision,
        COALESCE(p_headers_json, '{}'::jsonb), p_payload_jcs, p_payload_digest,
        p_traceparent, p_causation_id, p_correlation_id, v_now
    );

    RETURN p_event_id;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.append_event_v1(
    p_event_id uuid,
    p_consumers text[] DEFAULT NULL
) RETURNS timestamptz(6)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_row {$qSchema}.carrier_outbox%ROWTYPE;
    v_created_at timestamptz(6);
    v_consumer text;
    v_inserted_deliveries boolean := false;
BEGIN
    SELECT * INTO v_row
      FROM {$qSchema}.carrier_outbox co
     WHERE co.event_id = p_event_id
       AND co.published_at IS NULL
       AND co.tx_id < pg_catalog.pg_snapshot_xmin(pg_catalog.pg_current_snapshot())
     FOR UPDATE;

    IF NOT FOUND THEN
        RETURN NULL;
    END IF;

    v_created_at := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.events (
        event_id, event_type, schema_version, occurred_at, producer_cell, routing_scope,
        account_id, {$qScopeCol}, origin_scope_type, origin_scope_id,
        actor_type, actor_id, active_role_id, stream_key, stream_seq, revision,
        payload_jcs, payload_digest, traceparent, causation_id, correlation_id,
        headers_json, created_at
    ) VALUES (
        v_row.event_id, v_row.event_type, v_row.schema_version, v_row.occurred_at, v_row.producer_cell, v_row.routing_scope,
        v_row.account_id, v_row.{$qScopeCol}, v_row.origin_scope_type, v_row.origin_scope_id,
        v_row.actor_type, v_row.actor_id, v_row.active_role_id, v_row.stream_key, v_row.stream_seq, v_row.revision,
        v_row.payload_jcs, v_row.payload_digest, v_row.traceparent, v_row.causation_id, v_row.correlation_id,
        v_row.headers_json, v_created_at
    );

    IF p_consumers IS NOT NULL AND pg_catalog.cardinality(p_consumers) > 0 THEN
        FOR v_consumer IN
            SELECT DISTINCT pg_catalog.btrim(c)
              FROM pg_catalog.unnest(p_consumers) AS c
             WHERE pg_catalog.btrim(COALESCE(c, '')) <> ''
        LOOP
            INSERT INTO {$qSchema}.deliveries (
                event_id, event_created_at, consumer_name, stream_key, stream_seq,
                state, available_at, created_at, updated_at
            ) VALUES (
                v_row.event_id, v_created_at, v_consumer, v_row.stream_key, v_row.stream_seq,
                'pending', v_created_at, v_created_at, v_created_at
            )
            ON CONFLICT (created_at, consumer_name, event_id) DO NOTHING;
            v_inserted_deliveries := true;
        END LOOP;
    END IF;

    IF NOT v_inserted_deliveries THEN
        UPDATE {$qSchema}.events
           SET published_at = v_created_at
         WHERE created_at = v_created_at
           AND event_id = v_row.event_id
           AND published_at IS NULL;
    END IF;

    UPDATE {$qSchema}.carrier_outbox
       SET published_at = v_created_at
     WHERE event_id = v_row.event_id;

    RETURN v_created_at;
END;
\$\$;

-- Deprecated N-1 compatibility alias (remove in next release cycle)
CREATE OR REPLACE FUNCTION {$qSchema}.appendevt(
    p_event_id uuid,
    p_consumers text[] DEFAULT NULL
) RETURNS timestamptz(6)
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT {$qSchema}.append_event_v1(p_event_id, p_consumers);
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.enqueue_deliveries_v1(
    p_event_created_at timestamptz(6),
    p_event_id uuid,
    p_consumers text[]
) RETURNS integer
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_ev {$qSchema}.events%ROWTYPE;
    v_consumer text;
    v_inserted integer := 0;
    v_now timestamptz(6);
BEGIN
    SELECT * INTO v_ev
      FROM {$qSchema}.events e
     WHERE e.created_at = p_event_created_at
       AND e.event_id = p_event_id
     FOR UPDATE;

    IF NOT FOUND OR p_consumers IS NULL OR pg_catalog.cardinality(p_consumers) = 0 THEN
        RETURN 0;
    END IF;

    v_now := pg_catalog.clock_timestamp();

    FOR v_consumer IN
        SELECT DISTINCT pg_catalog.btrim(c)
          FROM pg_catalog.unnest(p_consumers) AS c
         WHERE pg_catalog.btrim(COALESCE(c, '')) <> ''
    LOOP
        INSERT INTO {$qSchema}.deliveries (
            event_id, event_created_at, consumer_name, stream_key, stream_seq,
            state, available_at, created_at, updated_at
        ) VALUES (
            v_ev.event_id, v_ev.created_at, v_consumer, v_ev.stream_key, v_ev.stream_seq,
            'pending', v_now, v_ev.created_at, v_now
        )
        ON CONFLICT (created_at, consumer_name, event_id) DO NOTHING;
        IF FOUND THEN
            v_inserted := v_inserted + 1;
        END IF;
    END LOOP;

    RETURN v_inserted;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.acquire_worker_lease_v1(
    p_lease_key text,
    p_holder_id text,
    p_ttl_seconds integer DEFAULT 30
) RETURNS TABLE (
    lease_key text,
    holder_id text,
    fencing_token bigint,
    lease_version bigint,
    lease_token uuid,
    expires_at timestamptz(6)
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
#variable_conflict use_column
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_ttl_seconds, 30)));

    RETURN QUERY
    INSERT INTO {$qSchema}.worker_leases AS wl (
        lease_key, holder_id, fencing_token, lease_token, expires_at, acquired_at, renewed_at
    ) VALUES (
        p_lease_key, p_holder_id, 1, pg_catalog.gen_random_uuid(), v_expires, v_now, v_now
    )
    ON CONFLICT (lease_key) DO UPDATE
       SET holder_id = EXCLUDED.holder_id,
           fencing_token = wl.fencing_token + 1,
           lease_token = EXCLUDED.lease_token,
           expires_at = EXCLUDED.expires_at,
           renewed_at = v_now
     WHERE wl.expires_at <= v_now
    RETURNING wl.lease_key, wl.holder_id, wl.fencing_token, wl.lease_version, wl.lease_token, wl.expires_at;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.renew_worker_lease_v1(
    p_lease_key text,
    p_holder_id text,
    p_fencing_token bigint,
    p_ttl_seconds integer DEFAULT 30
) RETURNS TABLE (
    lease_key text,
    holder_id text,
    fencing_token bigint,
    lease_version bigint,
    lease_token uuid,
    expires_at timestamptz(6)
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_ttl_seconds, 30)));

    RETURN QUERY
    UPDATE {$qSchema}.worker_leases AS wl
       SET expires_at = v_expires,
           renewed_at = v_now
     WHERE wl.lease_key = p_lease_key
       AND wl.holder_id = p_holder_id
       AND wl.fencing_token = p_fencing_token
       AND wl.expires_at > v_now
    RETURNING wl.lease_key, wl.holder_id, wl.fencing_token, wl.lease_version, wl.lease_token, wl.expires_at;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.release_worker_lease_v1(
    p_lease_key text,
    p_holder_id text,
    p_fencing_token bigint
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    UPDATE {$qSchema}.worker_leases wl
       SET expires_at = v_now,
           renewed_at = v_now
     WHERE wl.lease_key = p_lease_key
       AND wl.holder_id = p_holder_id
       AND wl.fencing_token = p_fencing_token
       AND wl.expires_at > v_now;

    RETURN FOUND;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.verify_worker_lease_v1(
    p_lease_key text,
    p_fencing_token bigint
) RETURNS boolean
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT EXISTS (
        SELECT 1
          FROM {$qSchema}.worker_leases wl
         WHERE wl.lease_key = p_lease_key
           AND wl.fencing_token = p_fencing_token
           AND wl.expires_at > pg_catalog.clock_timestamp()
    );
\$\$;

DROP FUNCTION IF EXISTS {$qSchema}.claim_deliveries_v1(text, text, integer, integer, text, bigint);

CREATE OR REPLACE FUNCTION {$qSchema}.claim_deliveries_v1(
    p_consumer_name text,
    p_worker_id text,
    p_lease_ttl_seconds integer DEFAULT 30,
    p_limit integer DEFAULT 50,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    delivery_id uuid,
    delivery_created_at timestamptz(6),
    event_id uuid,
    event_created_at timestamptz(6),
    event_type text,
    schema_version integer,
    occurred_at timestamptz(6),
    producer_cell text,
    routing_scope text,
    account_id uuid,
    {$qScopeCol} uuid,
    origin_scope_type text,
    origin_scope_id varchar(128),
    actor_type text,
    actor_id uuid,
    active_role_id uuid,
    stream_key varchar(191),
    stream_seq bigint,
    revision bigint,
    payload_jcs jsonb,
    payload_digest varchar(96),
    traceparent varchar(128),
    causation_id uuid,
    correlation_id uuid,
    attempts integer,
    out_of_order_deferrals integer,
    lease_token uuid,
    lease_expires_at timestamptz(6),
    last_acked_seq bigint,
    min_other_active_seq bigint
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
    v_safe_limit integer;
    v_event_created_at timestamptz(6)[];
    v_event_id uuid[];
BEGIN
    PERFORM 1
       FROM {$qSchema}.worker_leases wl
      WHERE wl.lease_key = p_lease_key
        AND wl.holder_id = p_worker_id
        AND wl.fencing_token = p_fencing_token
        AND wl.expires_at > pg_catalog.clock_timestamp()
        FOR SHARE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'worker_lease_fence_lost' USING ERRCODE = 'P0001';
    END IF;

    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_lease_ttl_seconds, 30)));
    v_safe_limit := LEAST(GREATEST(COALESCE(p_limit, 50), 1), 200);

    -- Bound the sweep to the claim batch. ORDER BY lease_expires_at matches
    -- idx_*_deliveries_leased so the index scan stops at LIMIT instead of sorting the backlog.
    -- Event closure is a following statement: data-modifying CTEs share a snapshot and would
    -- still see these rows as leased.
    WITH picked AS MATERIALIZED (
        SELECT d.created_at, d.id
          FROM {$qSchema}.deliveries d
         WHERE d.consumer_name = p_consumer_name
           AND d.state = 'leased'
           AND d.lease_expires_at <= v_now
           AND d.attempts >= {$maxAttempts}
         ORDER BY d.lease_expires_at ASC
         LIMIT v_safe_limit
           FOR UPDATE OF d SKIP LOCKED
    ),
    dlq_expired AS (
        UPDATE {$qSchema}.deliveries d
           SET state = 'dead_letter',
               dead_lettered_at = v_now,
               dlq_reason = 'max_attempts_exceeded',
               lease_token = NULL,
               lease_expires_at = NULL,
               lease_holder = NULL,
               worker_lease_key = NULL,
               worker_fencing_token = NULL,
               updated_at = v_now
          FROM picked p
         WHERE d.created_at = p.created_at
           AND d.id = p.id
        RETURNING d.event_created_at, d.event_id
    ),
    distinct_events AS (
        SELECT DISTINCT dlq_expired.event_created_at, dlq_expired.event_id
          FROM dlq_expired
    )
    SELECT
        COALESCE(array_agg(distinct_events.event_created_at ORDER BY distinct_events.event_created_at ASC, distinct_events.event_id ASC), '{}'),
        COALESCE(array_agg(distinct_events.event_id ORDER BY distinct_events.event_created_at ASC, distinct_events.event_id ASC), '{}')
      INTO v_event_created_at, v_event_id
      FROM distinct_events;

    IF v_event_id IS NOT NULL AND pg_catalog.cardinality(v_event_id) > 0 THEN
        WITH locked_events AS MATERIALIZED (
            SELECT e.created_at, e.event_id
              FROM pg_catalog.generate_series(1, pg_catalog.cardinality(v_event_id)) AS gs(i)
              JOIN {$qSchema}.events e
                ON e.created_at = v_event_created_at[gs.i]
               AND e.event_id = v_event_id[gs.i]
             ORDER BY e.created_at ASC, e.event_id ASC
               FOR UPDATE OF e
        )
        UPDATE {$qSchema}.events e
           SET published_at = COALESCE(e.published_at, v_now)
          FROM locked_events le
         WHERE e.created_at = le.created_at
           AND e.event_id = le.event_id
           AND e.published_at IS NULL
           AND NOT EXISTS (
               SELECT 1
                 FROM {$qSchema}.deliveries rem
                WHERE rem.created_at = e.created_at
                  AND rem.event_created_at = e.created_at
                  AND rem.event_id = e.event_id
                  AND rem.state IN ('pending', 'leased')
           );
    END IF;

    RETURN QUERY
    WITH candidates AS (
        SELECT d.created_at, d.id
          FROM {$qSchema}.deliveries d
         WHERE d.consumer_name = p_consumer_name
           AND d.attempts < {$maxAttempts}
           AND (
               (d.state = 'pending' AND d.available_at <= v_now)
               OR (d.state = 'leased' AND d.lease_expires_at <= v_now)
           )
           AND NOT EXISTS (
               SELECT 1
                 FROM {$qSchema}.deliveries earlier
                WHERE earlier.consumer_name = d.consumer_name
                  AND earlier.stream_key = d.stream_key
                  AND earlier.state IN ('pending', 'leased')
                  AND earlier.stream_seq < d.stream_seq
           )
           AND NOT EXISTS (
               SELECT 1
                 FROM {$qSchema}.deliveries active_l
                WHERE active_l.consumer_name = d.consumer_name
                  AND active_l.stream_key = d.stream_key
                  AND active_l.state = 'leased'
                  AND active_l.lease_expires_at > v_now
                  AND active_l.lease_holder IS DISTINCT FROM p_worker_id
           )
         ORDER BY d.stream_key ASC, d.stream_seq ASC, d.created_at ASC
         LIMIT v_safe_limit
           FOR UPDATE OF d SKIP LOCKED
    ),
    leased AS (
        UPDATE {$qSchema}.deliveries d
           SET state = 'leased',
               attempts = d.attempts + 1,
               lease_token = pg_catalog.gen_random_uuid(),
               lease_expires_at = v_expires,
               lease_holder = p_worker_id,
               worker_lease_key = p_lease_key,
               worker_fencing_token = p_fencing_token,
               updated_at = v_now
          FROM candidates c
         WHERE d.created_at = c.created_at
           AND d.id = c.id
        RETURNING d.*
    )
    SELECT
        l.id AS delivery_id,
        l.created_at AS delivery_created_at,
        e.event_id,
        e.created_at AS event_created_at,
        e.event_type,
        e.schema_version,
        e.occurred_at,
        e.producer_cell,
        e.routing_scope,
        e.account_id,
        e.{$qScopeCol},
        e.origin_scope_type,
        e.origin_scope_id,
        e.actor_type,
        e.actor_id,
        e.active_role_id,
        l.stream_key,
        l.stream_seq,
        e.revision,
        e.payload_jcs,
        e.payload_digest,
        e.traceparent,
        e.causation_id,
        e.correlation_id,
        l.attempts,
        l.out_of_order_deferrals,
        l.lease_token,
        l.lease_expires_at,
        COALESCE(csc.last_acked_seq, 0::bigint) AS last_acked_seq,
        (
            SELECT MIN(o.stream_seq)
              FROM {$qSchema}.deliveries o
             WHERE o.consumer_name = l.consumer_name
               AND o.stream_key = l.stream_key
               AND o.state IN ('pending', 'leased')
               AND NOT (o.created_at = l.created_at AND o.id = l.id)
               AND (o.state = 'pending' OR o.lease_holder IS DISTINCT FROM p_worker_id)
        ) AS min_other_active_seq
      FROM leased l
      JOIN {$qSchema}.events e
        ON e.created_at = l.event_created_at
       AND e.event_id = l.event_id
      LEFT JOIN {$qSchema}.consumer_stream_cursors csc
        ON csc.consumer_name = l.consumer_name
       AND csc.stream_key = l.stream_key
     ORDER BY l.stream_key ASC, l.stream_seq ASC, l.created_at ASC;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.ack_delivery_v1(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_consumer text;
    v_event_id uuid;
    v_event_created_at timestamptz(6);
    v_stream_key varchar(191);
    v_stream_seq bigint;
BEGIN
    v_now := pg_catalog.clock_timestamp();

    {$lockSettlementSql}
    UPDATE {$qSchema}.deliveries d
       SET state = 'acked',
           acked_at = v_now,
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
      FROM settlement_lease l
     WHERE d.created_at = l.created_at
       AND d.id = l.id
       AND l.lease_expires_at > pg_catalog.clock_timestamp()
       AND l.worker_expires_at > pg_catalog.clock_timestamp()
    RETURNING d.consumer_name, d.event_id, d.event_created_at, d.stream_key, d.stream_seq
         INTO v_consumer, v_event_id, v_event_created_at, v_stream_key, v_stream_seq;

    IF NOT FOUND THEN
        RETURN false;
    END IF;

    INSERT INTO {$qSchema}.carrier_inbox (
        consumer_name, event_id, stream_key, stream_seq, processed_at
    ) VALUES (
        v_consumer, v_event_id, v_stream_key, v_stream_seq, v_now
    )
    ON CONFLICT (consumer_name, event_id) DO NOTHING;

    INSERT INTO {$qSchema}.consumer_stream_cursors (
        consumer_name, stream_key, last_acked_seq, updated_at
    ) VALUES (
        v_consumer, v_stream_key, v_stream_seq, v_now
    )
    ON CONFLICT (consumer_name, stream_key) DO UPDATE
       SET last_acked_seq = GREATEST({$qSchema}.consumer_stream_cursors.last_acked_seq, EXCLUDED.last_acked_seq),
           updated_at = v_now;

    PERFORM 1
      FROM {$qSchema}.events e
     WHERE e.created_at = v_event_created_at
       AND e.event_id = v_event_id
       FOR UPDATE;

    UPDATE {$qSchema}.events e
       SET published_at = COALESCE(e.published_at, v_now)
     WHERE e.created_at = v_event_created_at
       AND e.event_id = v_event_id
       AND e.published_at IS NULL
       AND NOT EXISTS (
           SELECT 1
             FROM {$qSchema}.deliveries rem
            WHERE rem.created_at = v_event_created_at
              AND rem.event_created_at = v_event_created_at
              AND rem.event_id = v_event_id
              AND rem.state IN ('pending', 'leased')
       );

    RETURN true;
END;
\$\$;

-- Deprecated N-1 compatibility alias (remove in next release cycle)
CREATE OR REPLACE FUNCTION {$qSchema}.ackdelivery(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS boolean
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT {$qSchema}.ack_delivery_v1(p_created_at, p_delivery_id, p_lease_token, p_lease_key, p_fencing_token);
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.release_delivery_v1(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_defer_seconds integer DEFAULT 1,
    p_max_deferrals integer DEFAULT 120,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    released boolean,
    new_state text,
    out_of_order_deferrals integer,
    attempts integer
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_max_def integer;
    v_new_state text;
    v_deferrals integer;
    v_attempts integer;
    v_event_id uuid;
    v_event_created_at timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    v_max_def := GREATEST(1, COALESCE(p_max_deferrals, 120));

    {$lockSettlementSql}
    UPDATE {$qSchema}.deliveries d
       SET attempts = GREATEST(0, d.attempts - 1),
           out_of_order_deferrals = d.out_of_order_deferrals + 1,
           state = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN 'dead_letter'
               ELSE 'pending'
           END,
           dead_lettered_at = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN v_now
               ELSE NULL
           END,
           dlq_reason = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN 'out_of_order_timeout'
               ELSE d.dlq_reason
           END,
           available_at = v_now + pg_catalog.make_interval(secs => GREATEST(0, COALESCE(p_defer_seconds, 1))),
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
      FROM settlement_lease l
     WHERE d.created_at = l.created_at
       AND d.id = l.id
       AND l.lease_expires_at > pg_catalog.clock_timestamp()
       AND l.worker_expires_at > pg_catalog.clock_timestamp()
    RETURNING d.state, d.out_of_order_deferrals, d.attempts, d.event_id, d.event_created_at
         INTO v_new_state, v_deferrals, v_attempts, v_event_id, v_event_created_at;

    IF NOT FOUND THEN
        RETURN QUERY SELECT false, NULL::text, 0, 0;
        RETURN;
    END IF;

    IF v_new_state = 'dead_letter' THEN
        PERFORM 1
          FROM {$qSchema}.events e
         WHERE e.created_at = v_event_created_at
           AND e.event_id = v_event_id
           FOR UPDATE;

        UPDATE {$qSchema}.events e
           SET published_at = COALESCE(e.published_at, v_now)
         WHERE e.created_at = v_event_created_at
           AND e.event_id = v_event_id
           AND e.published_at IS NULL
           AND NOT EXISTS (
               SELECT 1
                 FROM {$qSchema}.deliveries rem
                WHERE rem.created_at = v_event_created_at
                  AND rem.event_created_at = v_event_created_at
                  AND rem.event_id = v_event_id
                  AND rem.state IN ('pending', 'leased')
           );
    END IF;

    RETURN QUERY SELECT true, v_new_state, v_deferrals, v_attempts;
END;
\$\$;

-- Deprecated N-1 compatibility alias (remove in next release cycle)
CREATE OR REPLACE FUNCTION {$qSchema}.releasedelivery(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_defer_seconds integer DEFAULT 1,
    p_max_deferrals integer DEFAULT 120,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    released boolean,
    new_state text,
    out_of_order_deferrals integer,
    attempts integer
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT * FROM {$qSchema}.release_delivery_v1(
        p_created_at, p_delivery_id, p_lease_token, p_defer_seconds, p_max_deferrals, p_lease_key, p_fencing_token
    );
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.fail_delivery_v1(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_backoff_seconds integer DEFAULT 2,
    p_error_code text DEFAULT NULL,
    p_error_detail text DEFAULT NULL,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    recorded boolean,
    new_state text,
    attempts integer
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_new_state text;
    v_attempts integer;
    v_event_id uuid;
    v_event_created_at timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();

    {$lockSettlementSql}
    UPDATE {$qSchema}.deliveries d
       SET state = CASE WHEN d.attempts >= {$maxAttempts} THEN 'dead_letter' ELSE 'pending' END,
           dead_lettered_at = CASE WHEN d.attempts >= {$maxAttempts} THEN v_now ELSE NULL END,
           dlq_reason = CASE
               WHEN d.attempts >= {$maxAttempts} THEN COALESCE(NULLIF(p_error_code, ''), 'max_attempts_exceeded')
               ELSE d.dlq_reason
           END,
           available_at = v_now + pg_catalog.make_interval(secs => GREATEST(0, COALESCE(p_backoff_seconds, 2))),
           last_error_code = p_error_code,
           last_error_detail = CASE
               WHEN p_error_detail IS NULL THEN NULL
               ELSE pg_catalog.left(p_error_detail, 512)
           END,
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
      FROM settlement_lease l
     WHERE d.created_at = l.created_at
       AND d.id = l.id
       AND l.lease_expires_at > pg_catalog.clock_timestamp()
       AND l.worker_expires_at > pg_catalog.clock_timestamp()
    RETURNING d.state, d.attempts, d.event_id, d.event_created_at
         INTO v_new_state, v_attempts, v_event_id, v_event_created_at;

    IF NOT FOUND THEN
        RETURN QUERY SELECT false, NULL::text, 0;
        RETURN;
    END IF;

    IF v_new_state = 'dead_letter' THEN
        PERFORM 1
          FROM {$qSchema}.events e
         WHERE e.created_at = v_event_created_at
           AND e.event_id = v_event_id
           FOR UPDATE;

        UPDATE {$qSchema}.events e
           SET published_at = COALESCE(e.published_at, v_now)
         WHERE e.created_at = v_event_created_at
           AND e.event_id = v_event_id
           AND e.published_at IS NULL
           AND NOT EXISTS (
               SELECT 1
                 FROM {$qSchema}.deliveries rem
                WHERE rem.created_at = v_event_created_at
                  AND rem.event_created_at = v_event_created_at
                  AND rem.event_id = v_event_id
                  AND rem.state IN ('pending', 'leased')
           );
    END IF;

    RETURN QUERY SELECT true, v_new_state, v_attempts;
END;
\$\$;

-- Deprecated N-1 compatibility alias (remove in next release cycle)
CREATE OR REPLACE FUNCTION {$qSchema}.faildelivery(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_backoff_seconds integer DEFAULT 2,
    p_error_code text DEFAULT NULL,
    p_error_detail text DEFAULT NULL,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    recorded boolean,
    new_state text,
    attempts integer
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT * FROM {$qSchema}.fail_delivery_v1(
        p_created_at, p_delivery_id, p_lease_token, p_backoff_seconds, p_error_code, p_error_detail, p_lease_key, p_fencing_token
    );
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.consumer_diagnostics_v1()
RETURNS TABLE (
    unpublished_events_count bigint,
    pending_deliveries_count bigint,
    leased_deliveries_count bigint,
    dead_letter_deliveries_count bigint,
    pending_intents_count bigint,
    uncertain_intents_count bigint,
    oldest_pending_age_ms bigint,
    total_out_of_order_deferrals bigint
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
SET statement_timeout = '2s'
AS \$\$
    WITH now_ts AS (
        SELECT pg_catalog.clock_timestamp() AS ts
    ),
    ev AS (
        SELECT count(*)::bigint AS unpublished_cnt,
               MIN(created_at) AS min_ev_created
          FROM {$qSchema}.events
         WHERE published_at IS NULL
    ),
    dlv AS (
        SELECT
            count(*) FILTER (WHERE state = 'pending')::bigint AS pending_cnt,
            count(*) FILTER (WHERE state = 'leased')::bigint AS leased_cnt,
            count(*) FILTER (WHERE state = 'dead_letter')::bigint AS dlq_cnt,
            COALESCE(SUM(out_of_order_deferrals), 0)::bigint AS total_deferrals,
            MIN(created_at) FILTER (WHERE state = 'pending') AS min_dlv_created
          FROM {$qSchema}.deliveries
    ),
    intents AS (
        SELECT
            count(*) FILTER (WHERE state = 'pending')::bigint AS pending_cnt,
            count(*) FILTER (WHERE state = 'uncertain')::bigint AS uncertain_cnt
          FROM {$qSchema}.integration_intents
    ),
    oldest AS (
        SELECT LEAST(ev.min_ev_created, dlv.min_dlv_created) AS oldest_ts
          FROM ev, dlv
    )
    SELECT
        ev.unpublished_cnt,
        dlv.pending_cnt,
        dlv.leased_cnt,
        dlv.dlq_cnt,
        intents.pending_cnt,
        intents.uncertain_cnt,
        CASE
            WHEN oldest.oldest_ts IS NULL THEN 0::bigint
            ELSE GREATEST(0::bigint, FLOOR(EXTRACT(EPOCH FROM (now_ts.ts - oldest.oldest_ts)) * 1000)::bigint)
        END AS oldest_pending_age_ms,
        dlv.total_deferrals
      FROM now_ts, ev, dlv, intents, oldest;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.sweep_unpublished_events_v1(
    p_stale_seconds integer DEFAULT 30,
    p_limit integer DEFAULT 1000
) RETURNS TABLE (
    event_id uuid,
    account_id uuid,
    created_at timestamptz(6),
    occurred_at_ms bigint
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT
        e.event_id,
        e.account_id,
        e.created_at,
        FLOOR(EXTRACT(EPOCH FROM e.occurred_at) * 1000)::bigint AS occurred_at_ms
      FROM {$qSchema}.events e
     WHERE e.published_at IS NULL
       AND e.created_at < pg_catalog.clock_timestamp() - pg_catalog.make_interval(secs => GREATEST(0, COALESCE(p_stale_seconds, 30)))
     ORDER BY e.created_at ASC
     LIMIT LEAST(GREATEST(COALESCE(p_limit, 1000), 1), 5000);
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.mark_event_published_v1(
    p_created_at timestamptz(6),
    p_event_id uuid
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
BEGIN
    UPDATE {$qSchema}.events e
       SET published_at = COALESCE(e.published_at, pg_catalog.clock_timestamp())
     WHERE e.created_at = p_created_at
       AND e.event_id = p_event_id
       AND e.published_at IS NULL;

    RETURN FOUND;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.replay_dlq_v1(
    p_delivery_ids uuid[],
    p_operator_id uuid,
    p_reason text
) RETURNS integer
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_replayed integer;
BEGIN
    IF p_delivery_ids IS NULL OR pg_catalog.cardinality(p_delivery_ids) = 0 THEN
        RETURN 0;
    END IF;
    IF pg_catalog.cardinality(p_delivery_ids) > 100 THEN
        RAISE EXCEPTION 'DLQ replay batch cannot exceed 100 deliveries per call.' USING ERRCODE = '22023';
    END IF;

    v_now := pg_catalog.clock_timestamp();

    WITH replayed AS (
        UPDATE {$qSchema}.deliveries d
           SET state = 'pending',
               attempts = 0,
               out_of_order_deferrals = 0,
               dead_lettered_at = NULL,
               dlq_reason = NULL,
               lease_token = NULL,
               lease_expires_at = NULL,
               lease_holder = NULL,
               worker_lease_key = NULL,
               worker_fencing_token = NULL,
               available_at = v_now,
               updated_at = v_now
         WHERE d.id = ANY(p_delivery_ids)
           AND d.state = 'dead_letter'
        RETURNING d.event_created_at, d.event_id
    ),
    reopened AS (
        UPDATE {$qSchema}.events e
           SET published_at = NULL
          FROM replayed r
         WHERE e.created_at = r.event_created_at
           AND e.event_id = r.event_id
    )
    SELECT pg_catalog.count(*) INTO v_replayed FROM replayed;

    INSERT INTO {$qSchema}.carrier_audit (action, operator_id, target_ids, reason, created_at)
    VALUES ('replay_dlq', p_operator_id, p_delivery_ids, COALESCE(p_reason, 'operator_replay'), v_now);

    RETURN v_replayed;
END;
\$\$;

DROP FUNCTION IF EXISTS {$qSchema}.enqueue_intent_v1(uuid, uuid, uuid, text, varchar, uuid, varchar, jsonb, timestamptz);
DROP FUNCTION IF EXISTS {$qSchema}.enqueue_intent_v1(uuid, uuid, uuid, text, varchar, uuid, varchar, jsonb, timestamptz, uuid);

CREATE OR REPLACE FUNCTION {$qSchema}.enqueue_intent_v1(
    p_id uuid,
    p_account_id uuid,
    p_scope_id uuid,
    p_intent_kind text,
    p_idempotency_key varchar(128),
    p_operation_id uuid,
    p_input_digest varchar(96),
    p_payload_jcs jsonb,
    p_expires_at timestamptz(6) DEFAULT NULL,
    p_effect_id uuid DEFAULT NULL
) RETURNS TABLE (
    id uuid,
    account_id uuid,
    scope_id uuid,
    intent_kind text,
    idempotency_key varchar(128),
    operation_id uuid,
    effect_id uuid,
    input_digest varchar(96),
    payload_jcs jsonb,
    state text,
    attempts integer,
    lease_epoch bigint,
    lease_token uuid,
    lease_expires_at timestamptz(6),
    expires_at timestamptz(6),
    remote_replayed boolean
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
#variable_conflict use_column
DECLARE
    v_existing {$qSchema}.integration_intents%ROWTYPE;
    v_now timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.integration_intents AS ci (
        id, account_id, scope_id, intent_kind, idempotency_key, operation_id, effect_id,
        input_digest, payload_jcs, state, available_at, expires_at, created_at, updated_at
    ) VALUES (
        p_id, p_account_id, p_scope_id, p_intent_kind, p_idempotency_key, p_operation_id,
        COALESCE(p_effect_id, p_operation_id),
        p_input_digest, p_payload_jcs, 'pending', v_now, p_expires_at, v_now, v_now
    )
    ON CONFLICT (account_id, idempotency_key) DO NOTHING
    RETURNING ci.* INTO v_existing;

    IF NOT FOUND THEN
        SELECT ci.* INTO STRICT v_existing
          FROM {$qSchema}.integration_intents ci
         WHERE ci.account_id = p_account_id
           AND ci.idempotency_key = p_idempotency_key
         FOR UPDATE;
    END IF;

    IF v_existing.scope_id IS DISTINCT FROM p_scope_id THEN
        RAISE EXCEPTION 'Intent scope mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;
    IF v_existing.intent_kind IS DISTINCT FROM p_intent_kind THEN
        RAISE EXCEPTION 'Intent kind mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;
    IF v_existing.input_digest IS DISTINCT FROM p_input_digest THEN
        RAISE EXCEPTION 'Intent input_digest mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;

    RETURN QUERY SELECT
        v_existing.id, v_existing.account_id, v_existing.scope_id, v_existing.intent_kind,
        v_existing.idempotency_key, v_existing.operation_id, v_existing.effect_id,
        v_existing.input_digest, v_existing.payload_jcs,
        v_existing.state, v_existing.attempts, v_existing.lease_epoch, v_existing.lease_token,
        v_existing.lease_expires_at, v_existing.expires_at, v_existing.remote_replayed;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.expire_submitting_intents_v1(
    p_limit integer DEFAULT 100
) RETURNS integer
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_updated integer;
BEGIN
    v_now := pg_catalog.clock_timestamp();

    WITH expired AS (
        SELECT ci.id
          FROM {$qSchema}.integration_intents ci
         WHERE ci.state = 'submitting'
           AND ci.lease_expires_at <= v_now
         ORDER BY ci.lease_expires_at ASC
         LIMIT LEAST(GREATEST(COALESCE(p_limit, 100), 1), 1000)
           FOR UPDATE OF ci SKIP LOCKED
    )
    UPDATE {$qSchema}.integration_intents ci
       SET state = 'uncertain',
           lease_token = NULL,
           lease_expires_at = NULL,
           last_error_code = COALESCE(ci.last_error_code, 'submitting_lease_expired'),
           updated_at = v_now
      FROM expired
     WHERE ci.id = expired.id;

    GET DIAGNOSTICS v_updated = ROW_COUNT;
    RETURN v_updated;
END;
\$\$;

DROP FUNCTION IF EXISTS {$qSchema}.claim_intents_v1(text, integer, integer);

CREATE OR REPLACE FUNCTION {$qSchema}.claim_intents_v1(
    p_state text DEFAULT 'pending',
    p_limit integer DEFAULT 1,
    p_lease_ttl_seconds integer DEFAULT 30
) RETURNS TABLE (
    id uuid,
    account_id uuid,
    scope_id uuid,
    intent_kind text,
    idempotency_key varchar(128),
    operation_id uuid,
    effect_id uuid,
    input_digest varchar(96),
    payload_jcs jsonb,
    state text,
    attempts integer,
    lease_epoch bigint,
    lease_token uuid,
    lease_expires_at timestamptz(6),
    expires_at timestamptz(6),
    remote_replayed boolean,
    is_expired boolean
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
    v_safe_limit integer;
BEGIN
    IF p_state NOT IN ('pending', 'uncertain') THEN
        RAISE EXCEPTION 'claim_intents_v1 only accepts pending or uncertain state.' USING ERRCODE = '22023';
    END IF;

    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_lease_ttl_seconds, 30)));
    v_safe_limit := LEAST(GREATEST(COALESCE(p_limit, 1), 1), 100);

    RETURN QUERY
    WITH candidates AS (
        SELECT ci.id
          FROM {$qSchema}.integration_intents ci
         WHERE ci.state = p_state
           AND ci.available_at <= v_now
           AND (ci.lease_expires_at IS NULL OR ci.lease_expires_at <= v_now)
         ORDER BY ci.available_at ASC, ci.created_at ASC
         LIMIT v_safe_limit
           FOR UPDATE OF ci SKIP LOCKED
    )
    UPDATE {$qSchema}.integration_intents ci
       SET state = CASE WHEN p_state = 'pending' THEN 'submitting' ELSE 'uncertain' END,
           attempts = ci.attempts + 1,
           lease_epoch = ci.lease_epoch + 1,
           lease_token = pg_catalog.gen_random_uuid(),
           lease_expires_at = v_expires,
           updated_at = v_now
      FROM candidates
     WHERE ci.id = candidates.id
    RETURNING
        ci.id, ci.account_id, ci.scope_id, ci.intent_kind,
        ci.idempotency_key, ci.operation_id, ci.effect_id, ci.input_digest, ci.payload_jcs,
        ci.state, ci.attempts, ci.lease_epoch, ci.lease_token,
        ci.lease_expires_at, ci.expires_at, ci.remote_replayed,
        (ci.expires_at IS NOT NULL AND ci.expires_at <= v_now) AS is_expired;
END;
\$\$;

DROP FUNCTION IF EXISTS {$qSchema}.transition_intent_v1(uuid, text, uuid, bigint, text, boolean, jsonb, text, text);

CREATE OR REPLACE FUNCTION {$qSchema}.transition_intent_v1(
    p_id uuid,
    p_expected_state text,
    p_lease_token uuid,
    p_lease_epoch bigint,
    p_target_state text,
    p_remote_replayed boolean DEFAULT NULL,
    p_remote_receipt_json jsonb DEFAULT NULL,
    p_error_code text DEFAULT NULL,
    p_error_redacted text DEFAULT NULL,
    p_retry_after_seconds integer DEFAULT NULL
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
BEGIN
    IF p_expected_state IN ('submitting', 'uncertain') AND p_target_state = 'pending' THEN
        RAISE EXCEPTION 'Forbidden intent transition % -> pending.', p_expected_state USING ERRCODE = '22023';
    END IF;
    IF p_target_state NOT IN ('submitting', 'completed', 'published', 'uncertain', 'superseded', 'expired_stale', 'dead_letter', 'failed') THEN
        RAISE EXCEPTION 'Invalid target intent state "%".', p_target_state USING ERRCODE = '22023';
    END IF;

    -- Lock row FIRST, THEN test lease_expires_at against live clock_timestamp() so lock wait cannot extend an expired lease.
    WITH locked_intent AS MATERIALIZED (
        SELECT ci.id, ci.lease_expires_at
          FROM {$qSchema}.integration_intents ci
         WHERE ci.id = p_id
           AND ci.state = p_expected_state
           AND ci.lease_token = p_lease_token
           AND ci.lease_epoch = p_lease_epoch
           FOR UPDATE
    )
    UPDATE {$qSchema}.integration_intents ci
       SET state = p_target_state,
           available_at = CASE
               WHEN p_target_state = 'uncertain' AND p_retry_after_seconds IS NOT NULL
               THEN pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => GREATEST(0, p_retry_after_seconds))
               ELSE ci.available_at
           END,
           lease_token = NULL,
           lease_expires_at = NULL,
           remote_replayed = COALESCE(p_remote_replayed, ci.remote_replayed),
           remote_receipt_json = COALESCE(p_remote_receipt_json, ci.remote_receipt_json),
           last_error_code = p_error_code,
           last_error_redacted = CASE
               WHEN p_error_redacted IS NULL THEN NULL
               ELSE pg_catalog.left(p_error_redacted, 512)
           END,
           updated_at = pg_catalog.clock_timestamp()
      FROM locked_intent li
     WHERE ci.id = li.id
       AND li.lease_expires_at IS NOT NULL
       AND li.lease_expires_at > pg_catalog.clock_timestamp();

    RETURN FOUND;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.allocate_effect_v1(
    p_id uuid,
    p_account_id uuid,
    p_scope_id uuid,
    p_effect_kind text,
    p_idempotency_key varchar(128),
    p_operation_id uuid,
    p_input_digest varchar(96),
    p_initial_status text DEFAULT {$initialEffectStatus}
) RETURNS TABLE (
    id uuid,
    account_id uuid,
    scope_id uuid,
    effect_kind text,
    idempotency_key varchar(128),
    operation_id uuid,
    input_digest varchar(96),
    status text,
    remote_replayed boolean,
    remote_status smallint
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
#variable_conflict use_column
DECLARE
    v_existing {$qSchema}.effects%ROWTYPE;
    v_now timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.effects AS ef (
        id, account_id, scope_id, effect_kind, idempotency_key, operation_id,
        input_digest, status, created_at, updated_at
    ) VALUES (
        p_id, p_account_id, p_scope_id, p_effect_kind, p_idempotency_key, p_operation_id,
        p_input_digest, p_initial_status, v_now, v_now
    )
    ON CONFLICT (account_id, effect_kind, idempotency_key) DO NOTHING
    RETURNING ef.* INTO v_existing;

    IF NOT FOUND THEN
        SELECT ef.* INTO STRICT v_existing
          FROM {$qSchema}.effects ef
         WHERE ef.account_id = p_account_id
           AND ef.effect_kind = p_effect_kind
           AND ef.idempotency_key = p_idempotency_key
         FOR UPDATE;
    END IF;

    IF v_existing.scope_id IS DISTINCT FROM p_scope_id THEN
        RAISE EXCEPTION 'Effect scope mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;
    IF v_existing.input_digest IS DISTINCT FROM p_input_digest THEN
        RAISE EXCEPTION 'Effect input_digest mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;

    RETURN QUERY SELECT
        v_existing.id, v_existing.account_id, v_existing.scope_id, v_existing.effect_kind,
        v_existing.idempotency_key, v_existing.operation_id, v_existing.input_digest,
        v_existing.status, v_existing.remote_replayed, v_existing.remote_status;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.finalize_effect_cas_v1(
    p_id uuid,
    p_scope_id uuid,
    p_expected_status text,
    p_operation_id uuid,
    p_target_status text,
    p_remote_replayed boolean DEFAULT false,
    p_remote_status smallint DEFAULT NULL,
    p_result_json jsonb DEFAULT NULL,
    p_error_code text DEFAULT NULL
) RETURNS TABLE (
    applied boolean,
    already_finalized boolean,
    current_status text
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_row {$qSchema}.effects%ROWTYPE;
BEGIN
    v_now := pg_catalog.clock_timestamp();

    SELECT * INTO v_row
      FROM {$qSchema}.effects ef
     WHERE ef.id = p_id
       AND ef.operation_id = p_operation_id
     FOR UPDATE;

    IF NOT FOUND THEN
        RETURN QUERY SELECT false, false, NULL::text;
        RETURN;
    END IF;

    IF v_row.scope_id IS DISTINCT FROM p_scope_id THEN
        RETURN QUERY SELECT false, false, v_row.status;
        RETURN;
    END IF;

    IF v_row.status = p_expected_status THEN
        UPDATE {$qSchema}.effects ef
           SET status = p_target_status,
               remote_replayed = (ef.remote_replayed OR COALESCE(p_remote_replayed, false)),
               remote_status = COALESCE(p_remote_status, ef.remote_status),
               result_json = COALESCE(p_result_json, ef.result_json),
               error_code = p_error_code,
               updated_at = v_now,
               completed_at = CASE
                   WHEN p_target_status IN ({$terminalSuccessList})
                       THEN COALESCE(ef.completed_at, v_now)
                   ELSE ef.completed_at
               END
         WHERE ef.id = p_id
           AND ef.scope_id IS NOT DISTINCT FROM p_scope_id
           AND ef.status = p_expected_status
           AND ef.operation_id = p_operation_id;

        RETURN QUERY SELECT true, false, p_target_status;
        RETURN;
    END IF;

    IF v_row.status = p_target_status THEN
        IF COALESCE(p_remote_replayed, false) AND NOT v_row.remote_replayed THEN
            UPDATE {$qSchema}.effects ef
               SET remote_replayed = true,
                   updated_at = v_now
             WHERE ef.id = p_id
               AND ef.operation_id = p_operation_id;
        END IF;

        RETURN QUERY SELECT false, true, v_row.status;
        RETURN;
    END IF;

    RETURN QUERY SELECT false, false, v_row.status;
END;
\$\$;
SQL;
    }

    /**
     * @param  non-empty-array<string, string>  $map
     */
    private static function buildSessionUserCaseSql(array $map): string
    {
        $lines = [];
        foreach ($map as $role => $cell) {
            $lines[] = sprintf("        WHEN '%s' THEN '%s'", $role, $cell);
        }

        return implode("\n", $lines);
    }
}
