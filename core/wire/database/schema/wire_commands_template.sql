-- Render with WireCommandStore::schemaSql() using the cell's schema, table and tenant account GUC.
-- The runtime role needs SELECT, INSERT, UPDATE and DELETE privileges for row locks and retention purge.
CREATE TABLE {{table}} (
    account_id        uuid NOT NULL,
    incarnation       varchar(128) COLLATE "C" NOT NULL,
    operation_name    varchar(128) COLLATE "C" NOT NULL,
    idempotency_key   varchar(128) COLLATE "C" NOT NULL,
    input_hash        varchar(96) COLLATE "C" NOT NULL,
    subject_hash      char(64) COLLATE "C" NOT NULL,
    response_status   smallint NOT NULL,
    response_data     json CHECK (pg_catalog.json_typeof(response_data) = 'object'),
    response_revision bigint CHECK (response_revision BETWEEN 0 AND 9007199254740991),
    expires_at        timestamptz(6) NOT NULL,
    created_at        timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (account_id, incarnation, operation_name, idempotency_key),
    CONSTRAINT wire_commands_status_ck CHECK ((response_status BETWEEN 100 AND 599) IS TRUE),
    CONSTRAINT wire_commands_input_hash_ck CHECK ((input_hash ~ '^jcs-sha256-v1:[0-9a-f]{64}$') IS TRUE),
    CONSTRAINT wire_commands_subject_hash_ck CHECK ((subject_hash ~ '^[0-9a-f]{64}$') IS TRUE)
);
CREATE INDEX ON {{table}} (expires_at);

ALTER TABLE {{table}} ENABLE ROW LEVEL SECURITY;
ALTER TABLE {{table}} FORCE ROW LEVEL SECURITY;

CREATE POLICY wire_commands_tenant_iso ON {{table}}
    USING (account_id = (SELECT CAST(NULLIF(pg_catalog.current_setting('{{account_guc}}', true), '') AS uuid)))
    WITH CHECK (account_id = (SELECT CAST(NULLIF(pg_catalog.current_setting('{{account_guc}}', true), '') AS uuid)));
