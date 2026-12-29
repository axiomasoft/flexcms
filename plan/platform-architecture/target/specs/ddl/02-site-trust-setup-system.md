# DDL 02: `site`, `trust`, `setup` и `system`

> Владельцы: `packages/site`, `packages/trust`, `packages/setup`, `packages/system` (все `SchemaScope::Tenant`). Заменяют legacy `sit_*` и `dlv_*` (решение A2).

## 1. `packages/site` (`flexcms/site:tenant`)

```sql
CREATE TABLE site_groups (
    installation_id uuid NOT NULL,
    group_id        uuid NOT NULL,
    handle          varchar(64) COLLATE "C" NOT NULL,
    title           varchar(160) NOT NULL,
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT site_groups_pk PRIMARY KEY (installation_id, group_id),
    CONSTRAINT site_groups_handle_uq UNIQUE (installation_id, handle),
    CONSTRAINT site_groups_ck CHECK (handle ~ '^[a-z0-9][a-z0-9-]{0,63}$')
);

CREATE TABLE site_sites (
    installation_id   uuid NOT NULL,
    site_id           uuid NOT NULL,
    group_id          uuid NULL,
    account_id        varchar(128) COLLATE "C" NOT NULL,
    handle            varchar(64) COLLATE "C" NOT NULL,
    title             varchar(160) NOT NULL,
    default_locale    varchar(16) COLLATE "C" NOT NULL,
    enabled_locales   jsonb NOT NULL,
    canonical_binding uuid NULL,
    is_active         boolean NOT NULL DEFAULT false,
    version           bigint NOT NULL DEFAULT 1,
    created_at        timestamptz(6) NOT NULL,
    updated_at        timestamptz(6) NOT NULL,
    CONSTRAINT site_sites_pk PRIMARY KEY (installation_id, site_id),
    CONSTRAINT site_sites_handle_uq UNIQUE (installation_id, handle),
    CONSTRAINT site_sites_group_fk FOREIGN KEY (installation_id, group_id)
        REFERENCES site_groups (installation_id, group_id) ON DELETE RESTRICT,
    CONSTRAINT site_sites_ck CHECK (
        account_id <> '' AND handle ~ '^[a-z0-9][a-z0-9-]{0,63}$'
        AND version > 0
        AND (jsonb_typeof(enabled_locales) = 'array' AND jsonb_array_length(enabled_locales) >= 1) IS TRUE
    )
);

-- Longest-Specific-Match: host + path_prefix (нормализация через PHP 8.5 Uri\Rfc3986\Uri)
CREATE TABLE site_bindings (
    installation_id uuid NOT NULL,
    binding_id      uuid NOT NULL,
    site_id         uuid NOT NULL,
    host            varchar(253) COLLATE "C" NOT NULL,
    path_prefix     varchar(256) COLLATE "C" NOT NULL DEFAULT '/',
    locale          varchar(16) COLLATE "C" NULL,
    is_canonical    boolean NOT NULL DEFAULT false,
    is_active       boolean NOT NULL DEFAULT true,
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT site_bindings_pk PRIMARY KEY (installation_id, binding_id),
    CONSTRAINT site_bindings_site_binding_uq UNIQUE (installation_id, site_id, binding_id),
    CONSTRAINT site_bindings_host_prefix_uq UNIQUE (installation_id, host, path_prefix),
    CONSTRAINT site_bindings_site_fk FOREIGN KEY (installation_id, site_id)
        REFERENCES site_sites (installation_id, site_id) ON DELETE RESTRICT,
    CONSTRAINT site_bindings_ck CHECK (
        host = lower(host) AND host <> '' AND position('..' IN host) = 0
        AND left(path_prefix, 1) = '/'
        AND position('//' IN path_prefix) = 0
        AND (path_prefix = '/' OR right(path_prefix, 1) <> '/')
    )
);
CREATE UNIQUE INDEX site_bindings_canonical_uq
    ON site_bindings (installation_id, site_id)
    WHERE is_canonical IS TRUE;
CREATE INDEX site_bindings_lookup_ix
    ON site_bindings (installation_id, host, char_length(path_prefix) DESC)
    WHERE is_active IS TRUE;

ALTER TABLE site_sites
    ADD CONSTRAINT site_sites_canonical_binding_fk
    FOREIGN KEY (installation_id, site_id, canonical_binding)
    REFERENCES site_bindings (installation_id, site_id, binding_id)
    DEFERRABLE INITIALLY DEFERRED;

-- Раздельные таблицы сотрудников и покупателей (DR-26)
CREATE TABLE users (
    id                 uuid PRIMARY KEY,
    installation_id    uuid NOT NULL,
    email              varchar(191) COLLATE "C" NOT NULL,
    name               varchar(160) NOT NULL,
    password           varchar(255) NOT NULL,
    mfa_secret         text NULL,
    mfa_confirmed_at   timestamptz(6) NULL,
    is_active          boolean NOT NULL DEFAULT true,
    version            bigint NOT NULL DEFAULT 1,
    revoked_at         timestamptz(6) NULL,
    created_at         timestamptz(6) NOT NULL,
    updated_at         timestamptz(6) NOT NULL,
    CONSTRAINT users_email_uq UNIQUE (installation_id, email),
    CONSTRAINT users_ck CHECK (email = lower(email) AND btrim(email) <> '' AND version > 0)
);

CREATE TABLE customers (
    id                 uuid PRIMARY KEY,
    installation_id    uuid NOT NULL,
    site_id            uuid NOT NULL,
    email              varchar(191) COLLATE "C" NOT NULL,
    name               varchar(160) NOT NULL,
    password           varchar(255) NOT NULL,
    email_verified_at  timestamptz(6) NULL,
    is_active          boolean NOT NULL DEFAULT true,
    version            bigint NOT NULL DEFAULT 1,
    revoked_at         timestamptz(6) NULL,
    created_at         timestamptz(6) NOT NULL,
    updated_at         timestamptz(6) NOT NULL,
    CONSTRAINT customers_email_uq UNIQUE (installation_id, site_id, email),
    CONSTRAINT customers_site_fk FOREIGN KEY (installation_id, site_id)
        REFERENCES site_sites (installation_id, site_id) ON DELETE RESTRICT,
    CONSTRAINT customers_ck CHECK (email = lower(email) AND btrim(email) <> '' AND version > 0)
);
```

**SQL Longest-Specific-Match (отсекает `/engineering` при префиксе `/en`):**
```sql
SELECT b.site_id, b.binding_id, b.host, b.path_prefix, b.locale, s.default_locale
  FROM site_bindings b
  JOIN site_sites s
    ON s.installation_id = b.installation_id AND s.site_id = b.site_id
 WHERE b.installation_id = :installation_id
   AND b.host = :normalized_host
   AND b.is_active IS TRUE
   AND s.is_active IS TRUE
   AND (
        b.path_prefix = '/'
        OR :normalized_path = b.path_prefix
        OR left(:normalized_path, char_length(b.path_prefix) + 1) = b.path_prefix || '/'
   )
 ORDER BY char_length(b.path_prefix) DESC
 LIMIT 1;
-- 0 строк -> HTTP 421 misdirected_host (НИКОГДА не fallback на Primary Site!)
```

## 2. `packages/trust` (`flexcms/trust:tenant`)

```sql
CREATE TABLE trs_trust_roots (
    installation_id uuid NOT NULL,
    kid             varchar(64) COLLATE "C" NOT NULL,
    purpose         varchar(32) COLLATE "C" NOT NULL,
    public_key_hex  char(64) NOT NULL,
    status          varchar(16) NOT NULL,
    not_before      timestamptz(6) NOT NULL,
    not_after       timestamptz(6) NULL,
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT trs_trust_roots_pk PRIMARY KEY (installation_id, kid),
    CONSTRAINT trs_trust_roots_ck CHECK (
        purpose IN ('release', 'entitlement', 'catalog', 'data_package', 'root_rotation')
        AND status IN ('active', 'retiring', 'revoked')
        AND public_key_hex ~ '^[0-9a-f]{64}$'
    )
);

CREATE TABLE trs_sequences (
    installation_id uuid NOT NULL,
    stream          varchar(64) COLLATE "C" NOT NULL,
    issuer          varchar(64) COLLATE "C" NOT NULL,
    floor_sequence  bigint NOT NULL DEFAULT 0,
    last_digest     char(64) NULL,
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT trs_sequences_pk PRIMARY KEY (installation_id, stream, issuer),
    CONSTRAINT trs_sequences_ck CHECK (
        floor_sequence >= 0
        AND (floor_sequence = 0 AND last_digest IS NULL OR floor_sequence > 0 AND last_digest ~ '^[0-9a-f]{64}$')
    )
);

CREATE TABLE trs_receipts (
    installation_id uuid NOT NULL,
    issuer          varchar(64) COLLATE "C" NOT NULL,
    sequence        bigint NOT NULL,
    receipt_id      uuid NOT NULL,
    stream          varchar(64) COLLATE "C" NOT NULL,
    envelope_digest char(64) NOT NULL,
    payload_digest  char(64) NOT NULL,
    applied_at      timestamptz(6) NOT NULL,
    CONSTRAINT trs_receipts_pk PRIMARY KEY (installation_id, issuer, sequence),
    CONSTRAINT trs_receipts_id_uq UNIQUE (installation_id, issuer, receipt_id),
    CONSTRAINT trs_receipts_ck CHECK (
        sequence > 0 AND envelope_digest ~ '^[0-9a-f]{64}$' AND payload_digest ~ '^[0-9a-f]{64}$'
    )
);
```

## 3. `packages/setup` (`flexcms/setup:tenant`)

```sql
CREATE TABLE stp_steps (
    installation_id      uuid NOT NULL,
    operation_id         uuid NOT NULL,
    step                 varchar(96) COLLATE "C" NOT NULL,
    site_id              uuid NULL,
    input_hash           char(64) NOT NULL,
    attempt              integer NOT NULL,
    stage                varchar(16) NOT NULL,
    postcondition_digest char(64) NULL,
    result_refs          jsonb NULL,
    error_code           varchar(64) NULL,
    updated_at           timestamptz(6) NOT NULL,
    CONSTRAINT stp_steps_pk PRIMARY KEY (installation_id, operation_id, step),
    CONSTRAINT stp_steps_ck CHECK (
        attempt > 0 AND btrim(step) <> '' AND input_hash ~ '^[0-9a-f]{64}$'
        AND stage IN ('pending', 'running', 'done', 'failed')
        AND ((stage = 'done') = (postcondition_digest IS NOT NULL AND result_refs IS NOT NULL))
    )
);
CREATE INDEX stp_steps_open_ix ON stp_steps (installation_id, operation_id) WHERE stage <> 'done';
```

## 4. `packages/system` (`flexcms/system:tenant`)

```sql
CREATE TABLE sys_installations (
    installation_id      uuid PRIMARY KEY,
    edition              varchar(32) COLLATE "C" NOT NULL,
    activation_id        uuid NOT NULL,
    deployment_id        varchar(128) COLLATE "C" NOT NULL,
    account_id           varchar(128) COLLATE "C" NOT NULL,
    binding_id           varchar(128) COLLATE "C" NOT NULL,
    binding_generation   bigint NOT NULL,
    account_incarnation  varchar(128) COLLATE "C" NOT NULL,
    restore_epoch        char(64) NOT NULL,
    desired_release      varchar(128) COLLATE "C" NOT NULL,
    active_release       varchar(128) COLLATE "C" NULL,
    stage                varchar(16) NOT NULL,
    restriction_position bigint NOT NULL DEFAULT 0,
    restriction_digest   char(64) NULL,
    updated_at           timestamptz(6) NOT NULL,
    CONSTRAINT sys_installations_ck CHECK (
        edition IN ('cms', 'store', 'store-enterprise', 'agency')
        AND binding_generation >= 1
        AND restore_epoch ~ '^[0-9a-f]{64}$'
        AND stage IN ('installing', 'validating', 'ready', 'recovering')
        AND (stage <> 'ready' OR active_release IS NOT DISTINCT FROM desired_release)
        AND ((restriction_position = 0 AND restriction_digest IS NULL)
          OR (restriction_position > 0 AND restriction_digest ~ '^[0-9a-f]{64}$'))
    )
);
CREATE UNIQUE INDEX sys_installations_singleton_uq ON sys_installations ((true));

CREATE TABLE sys_restrictions (
    installation_id uuid NOT NULL,
    position        bigint NOT NULL,
    change_id       uuid NOT NULL,
    phase           varchar(16) NOT NULL,
    owner           varchar(64) COLLATE "C" NOT NULL,
    target_ref      varchar(256) COLLATE "C" NOT NULL,
    entry_digest    char(64) NOT NULL,
    applied_at      timestamptz(6) NOT NULL,
    CONSTRAINT sys_restrictions_pk PRIMARY KEY (installation_id, position),
    CONSTRAINT sys_restrictions_change_phase_uq UNIQUE (installation_id, change_id, phase),
    CONSTRAINT sys_restrictions_ck CHECK (
        position > 0 AND phase IN ('intent', 'confirmed') AND entry_digest ~ '^[0-9a-f]{64}$'
    )
);
```

**SQL `RotateRestoreEpoch` (выполняется под `FOR UPDATE` на `sys_installations`, `stage = 'recovering'`):**
```sql
UPDATE sys_installations
   SET restore_epoch      = :new_epoch,
       binding_generation = CASE WHEN :binding_changed THEN binding_generation + 1 ELSE binding_generation END,
       stage              = 'recovering',
       updated_at         = clock_timestamp()
 WHERE installation_id = :installation_id
   AND restore_epoch   = :expected_old_epoch
RETURNING restore_epoch, binding_generation;
```
