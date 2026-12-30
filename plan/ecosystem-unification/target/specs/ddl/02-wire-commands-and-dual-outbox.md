# DDL 02: `<app>_wire_commands` (единый PG 17+) и усиленный `core/outbox` (v3.2)

> Владельцы: `core/wire`, `core/outbox`. Фаза `P04`.
> **Запрет PG 18 `uuidv7()`:** на PG 17 используются app-generated `UuidV7` (из `core/kernel`) и `gen_random_uuid()` для `lease_token`.

```sql
-- Шаблон идемпотентности Wire (префикс [a-z][a-z0-9_]{0,48}_wire_commands).
-- Совместим с живым WireCommandStore: jcs-sha256-v1:<64hex>, incarnation до 128 символов, expires_at выставляется в INSERT.
CREATE TABLE {{table}} (
    account_id        uuid NOT NULL,
    incarnation       varchar(128) COLLATE "C" NOT NULL,
    operation_name    varchar(128) COLLATE "C" NOT NULL,
    idempotency_key   varchar(128) COLLATE "C" NOT NULL,
    input_hash        varchar(96) COLLATE "C" NOT NULL,
    subject_hash      char(64) COLLATE "C" NOT NULL,
    response_status   smallint NOT NULL,
    response_data     json,
    response_revision bigint,
    expires_at        timestamptz(6) NOT NULL,
    created_at        timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, incarnation, operation_name, idempotency_key),
    CONSTRAINT wire_commands_status_ck CHECK ((response_status BETWEEN 100 AND 599) IS TRUE),
    CONSTRAINT wire_commands_input_hash_ck CHECK ((input_hash ~ '^jcs-sha256-v1:[0-9a-f]{64}$') IS TRUE),
    CONSTRAINT wire_commands_subject_hash_ck CHECK ((subject_hash ~ '^[0-9a-f]{64}$') IS TRUE)
);
CREATE INDEX ON {{table}} (expires_at);
ALTER TABLE {{table}} ENABLE ROW LEVEL SECURITY;
ALTER TABLE {{table}} FORCE ROW LEVEL SECURITY;
CREATE POLICY wire_commands_tenant_iso ON {{table}}
    USING (account_id = (SELECT CAST(NULLIF(current_setting('{{account_guc}}', true), '') AS uuid)))
    WITH CHECK (account_id = (SELECT CAST(NULLIF(current_setting('{{account_guc}}', true), '') AS uuid)));

-- Режим classic (новый ClassicOutboxDriver): ordering, lease, reaper-индекс, дедупликация потребителя.
-- ВАЖНО: существующие sys_outbox_messages / sys_inbox_messages НЕ удаляются в P04 — перенос ~20 потребителей идёт в P09.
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

-- Режим partitioned-pg (схема integration): 1-в-1 соответствие живому carrier_intents + IntentState (9 статусов)!
-- Переименование fencing_token -> lease_epoch выполняется атомарно в таблице, 3 рутинах и IntentRecord.
CREATE TABLE integration_intents (
    id               uuid PRIMARY KEY,
    account_id       uuid NOT NULL,
    operation_id     uuid NOT NULL UNIQUE,
    effect_id        uuid NOT NULL UNIQUE,
    idempotency_key  varchar(128) COLLATE "C" NOT NULL,
    input_digest     varchar(96) COLLATE "C" NOT NULL,
    payload_jcs      jsonb NOT NULL,
    state            varchar(24) COLLATE "C" NOT NULL,
    attempts         integer NOT NULL DEFAULT 0,
    lease_token      uuid,
    lease_epoch      bigint NOT NULL DEFAULT 0,
    lease_expires_at timestamptz(6),
    available_at     timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    last_error       text,
    created_at       timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    updated_at       timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, idempotency_key),
    CONSTRAINT integration_intents_state_ck CHECK ((
        state IN ('pending', 'submitting', 'uncertain', 'completed', 'published', 'superseded', 'expired_stale', 'dead_letter', 'failed')
    ) IS TRUE),
    CONSTRAINT integration_intents_digest_ck CHECK ((input_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$') IS TRUE),
    CONSTRAINT integration_intents_epoch_ck CHECK ((lease_epoch >= 0) IS TRUE)
);
CREATE INDEX integration_intents_claim_ix ON integration_intents (state, available_at, lease_expires_at);

-- Таблицы, требуемые RemoteCustodyEffectStore и FencedConsumer (без DEFAULT uuidv7())
CREATE TABLE effects (
    effect_id      uuid PRIMARY KEY,
    account_id     uuid NOT NULL,
    intent_id      uuid NOT NULL REFERENCES integration_intents (id) ON DELETE RESTRICT,
    status         varchar(24) COLLATE "C" NOT NULL,
    external_ref   varchar(256) COLLATE "C",
    outcome_jcs    jsonb,
    recorded_at    timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT effects_status_ck CHECK ((status IN ('applied', 'uncertain', 'aborted')) IS TRUE)
);

CREATE TABLE worker_leases (
    lease_key        varchar(128) COLLATE "C" PRIMARY KEY,
    owner_id         varchar(128) COLLATE "C" NOT NULL,
    lease_token      uuid NOT NULL DEFAULT gen_random_uuid(),
    lease_epoch      bigint NOT NULL DEFAULT 1,
    lease_expires_at timestamptz(6) NOT NULL,
    updated_at       timestamptz(6) NOT NULL DEFAULT clock_timestamp()
);
```

## Обязательные PG-рутины (`core/outbox/src/Schema/RoutineDdlBuilder.php`)
- `claim_intents_v1(p_limit int, p_lease_seconds int)` — переводит `pending → submitting`, выдаёт `lease_token = gen_random_uuid()`, инкрементирует `lease_epoch`.
- `transition_intent_v1(p_id uuid, p_state text, p_lease_token uuid, p_lease_epoch bigint, ...)` — CAS-проверка `(lease_token, lease_epoch)`.
- `expire_submitting_intents_v1()` — переводит просроченные `submitting → uncertain`.
