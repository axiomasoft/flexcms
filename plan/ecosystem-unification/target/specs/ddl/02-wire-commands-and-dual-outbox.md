# DDL 02: `<app>_wire_commands` (единый PG 17+) и усиленный `core/outbox`

> Владельцы: `core/wire`, `core/outbox`. Фаза `P04`.

```sql
-- Шаблон идемпотентности Wire (регулярка конструктора требует префикс: [a-z][a-z0-9_]{0,48}_wire_commands)
CREATE TABLE {{table}} (
    account_id        uuid NOT NULL,
    incarnation       varchar(64) COLLATE "C" NOT NULL,
    operation_name    varchar(128) COLLATE "C" NOT NULL,
    idempotency_key   varchar(128) COLLATE "C" NOT NULL,
    input_hash        char(64) COLLATE "C" NOT NULL,
    subject_hash      char(64) COLLATE "C" NOT NULL,
    response_status   smallint NOT NULL,
    response_data     json,
    response_revision bigint,
    expires_at        timestamptz(6) NOT NULL,
    created_at        timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, incarnation, operation_name, idempotency_key),
    CONSTRAINT wire_commands_status_ck CHECK ((response_status BETWEEN 100 AND 599) IS TRUE),
    CONSTRAINT wire_commands_input_hash_ck CHECK ((input_hash ~ '^[0-9a-f]{64}$') IS TRUE),
    CONSTRAINT wire_commands_subject_hash_ck CHECK ((subject_hash ~ '^[0-9a-f]{64}$') IS TRUE)
);
CREATE INDEX ON {{table}} (expires_at);
ALTER TABLE {{table}} ENABLE ROW LEVEL SECURITY;
ALTER TABLE {{table}} FORCE ROW LEVEL SECURITY;
CREATE POLICY wire_commands_tenant_iso ON {{table}}
    USING (account_id = (SELECT CAST(NULLIF(current_setting('{{account_guc}}', true), '') AS uuid)))
    WITH CHECK (account_id = (SELECT CAST(NULLIF(current_setting('{{account_guc}}', true), '') AS uuid)));

-- Режим classic: ordering, lease, reaper-индекс, дедупликация потребителя (sys_outbox_receipts)
CREATE TABLE sys_outbox_events (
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
    available_at     timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    last_error       text,
    created_at       timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    processed_at     timestamptz(6),
    CONSTRAINT sys_outbox_events_status_ck CHECK ((status IN ('pending', 'processing', 'sent', 'failed')) IS TRUE),
    CONSTRAINT sys_outbox_events_attempts_ck CHECK ((attempts >= 0) IS TRUE)
);
CREATE INDEX sys_outbox_events_pending_ix ON sys_outbox_events (ordering_key, seq) WHERE status = 'pending';
CREATE INDEX sys_outbox_events_reaper_ix ON sys_outbox_events (lease_expires_at) WHERE status = 'processing';
CREATE INDEX sys_outbox_events_purge_ix ON sys_outbox_events (processed_at) WHERE status = 'sent';

CREATE TABLE sys_outbox_receipts (
    consumer    varchar(128) COLLATE "C" NOT NULL,
    event_id    uuid NOT NULL,
    received_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (consumer, event_id)
);

-- Режим partitioned-pg (схема integration): 3-фазный remote custody с fencing-токеном lease_epoch (S06)
CREATE TABLE integration_intents (
    intent_id      uuid PRIMARY KEY,
    effect_id      uuid NOT NULL UNIQUE,
    account_id     uuid NOT NULL,
    operation_name varchar(128) COLLATE "C" NOT NULL,
    payload_digest char(64) COLLATE "C" NOT NULL,
    state          varchar(24) COLLATE "C" NOT NULL,
    attempts       integer NOT NULL DEFAULT 0,
    lease_owner    varchar(128) COLLATE "C",
    lease_epoch    bigint NOT NULL DEFAULT 0,
    lease_until    timestamptz(6),
    last_outcome   jsonb,
    created_at     timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    updated_at     timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT integration_intents_state_ck CHECK ((state IN ('pending', 'in_flight', 'uncertain', 'confirmed', 'aborted')) IS TRUE),
    CONSTRAINT integration_intents_digest_ck CHECK ((payload_digest ~ '^[0-9a-f]{64}$') IS TRUE),
    CONSTRAINT integration_intents_epoch_ck CHECK ((lease_epoch >= 0) IS TRUE)
);
CREATE INDEX integration_intents_claim_ix ON integration_intents (state, lease_until);
```
