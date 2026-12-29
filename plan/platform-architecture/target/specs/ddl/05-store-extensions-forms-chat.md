# DDL 05: `store`, `extensions`, `forms`, `chat` и `migrate`

> Владельцы: `products/store/core` (`str_*`), `commerz/sales` (`cmz_checkout_offers`), `packages/extensions` (`ext_*`), `packages/forms` (`frm_*`), `products/chat` (`cht_site_spaces`), `packages/migrate` (`mig_*`).

## 1. `products/store/core` (`flexstore/store:tenant`) и `cmz_checkout_offers`

```sql
CREATE TABLE str_cart_access (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    cart_id         uuid NOT NULL,
    subject_hash    char(64) NOT NULL,
    restore_epoch   char(64) NOT NULL,
    generation      integer NOT NULL DEFAULT 1,
    revoked_at      timestamptz(6) NULL,
    CONSTRAINT str_cart_access_pk PRIMARY KEY (installation_id, cart_id),
    CONSTRAINT str_cart_access_ck CHECK (
        subject_hash ~ '^[0-9a-f]{64}$' AND restore_epoch ~ '^[0-9a-f]{64}$' AND generation > 0
    )
);

CREATE TABLE str_catalog_links (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    channel_id      uuid NOT NULL,
    alias           varchar(64) COLLATE "C" NOT NULL,
    sellable        varchar(191) COLLATE "C" NOT NULL,
    item_id         uuid NOT NULL,
    CONSTRAINT str_catalog_links_pk PRIMARY KEY (installation_id, site_id, channel_id, alias)
);

CREATE TABLE str_catalog_requests (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    channel_id      uuid NOT NULL,
    subject_id      uuid NOT NULL,
    request_id      uuid NOT NULL,
    fingerprint     char(64) NOT NULL,
    CONSTRAINT str_catalog_requests_pk PRIMARY KEY (installation_id, site_id, channel_id, subject_id, request_id)
);
```

**Критический SQL `SaleTermsGuard` и `OutboxDispatcher` (без дополнительных таблиц):**
```sql
-- В отдельном SQL-операторе ДО чтения доменных строк под READ COMMITTED!
-- Пара ключей фиксирована на всех релизах: 1129142785 (0x434D5A01), 1
SELECT pg_advisory_xact_lock_shared(1129142785, 1); -- чтение / котировка / ConfirmedCheckout
SELECT pg_advisory_xact_lock(1129142785, 1);        -- любые правки цен / каталога / доставки / прав / salesOpen

-- OutboxDispatcher захват (поверх существующей cmz_outbox_messages)
SELECT id, event_id, payload, attempts, available_at
  FROM cmz_outbox_messages
 WHERE delivered_at IS NULL
   AND available_at <= clock_timestamp()
   AND available_at <> 'infinity'::timestamptz
 ORDER BY available_at ASC, id ASC
 LIMIT :batch
   FOR UPDATE SKIP LOCKED;
-- После 3 истёкших попыток (lease 300s, backoff 30s/60s):
-- SET available_at = 'infinity'::timestamptz, last_error = :safe_code (needs_review)
```

*(3 DDL-усиления для `cmz_checkout_offers` — составной FK, partial prune-индекс и триггер `cmz_checkout_offers_guard` — зафиксированы в [UR-04](../upstream-requests/UR-04-commerz.md).)*

## 2. `packages/extensions` (`flexcms/extensions:tenant`)

```sql
CREATE TABLE ext_packages (
    installation_id uuid NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    version         varchar(64) COLLATE "C" NOT NULL,
    digest          char(64) NOT NULL,
    kind            varchar(16) NOT NULL,
    status          varchar(16) NOT NULL,
    manifest_json   jsonb NOT NULL,
    installed_at    timestamptz(6) NOT NULL,
    CONSTRAINT ext_packages_pk PRIMARY KEY (installation_id, package_id, version),
    CONSTRAINT ext_packages_ck CHECK (kind IN ('data', 'block', 'theme') AND digest ~ '^[0-9a-f]{64}$')
);

CREATE TABLE ext_purchases (
    installation_id uuid NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    entitlement_id  uuid NOT NULL,
    receipt_digest  char(64) NOT NULL,
    expires_at      timestamptz(6) NULL,
    status          varchar(16) NOT NULL,
    CONSTRAINT ext_purchases_pk PRIMARY KEY (installation_id, package_id)
);

CREATE TABLE ext_site_grants (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    digest          char(64) NOT NULL,
    grant_version   bigint NOT NULL DEFAULT 1,
    enabled         boolean NOT NULL DEFAULT false,
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT ext_site_grants_pk PRIMARY KEY (installation_id, site_id, package_id),
    CONSTRAINT ext_site_grants_ck CHECK (grant_version > 0 AND digest ~ '^[0-9a-f]{64}$')
);

CREATE TABLE ext_requests (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    action          varchar(16) NOT NULL,
    operation_key   varchar(128) COLLATE "C" NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    desired_version varchar(64) COLLATE "C" NOT NULL,
    expected_ver    bigint NOT NULL,
    input_hash      char(64) NOT NULL,
    stage           varchar(16) NOT NULL DEFAULT 'requested',
    restore_epoch   char(64) NOT NULL,
    lease_no        bigint NOT NULL DEFAULT 0,
    lease_owner     uuid NULL,
    lease_until     timestamptz(6) NULL,
    available_at    timestamptz(6) NOT NULL,
    error_code      varchar(64) NULL,
    result_refs     jsonb NULL,
    CONSTRAINT ext_requests_pk PRIMARY KEY (installation_id, site_id, action, operation_key),
    CONSTRAINT ext_requests_ck CHECK (
        action IN ('install', 'enable', 'disable')
        AND stage IN ('requested', 'claimed', 'verified', 'prepared', 'enabled', 'disabled', 'rejected')
        AND (lease_owner IS NULL) = (lease_until IS NULL)
        AND restore_epoch ~ '^[0-9a-f]{64}$'
    )
);
CREATE UNIQUE INDEX ext_requests_pending_uq
    ON ext_requests (installation_id, package_id)
    WHERE stage IN ('requested', 'claimed', 'verified', 'prepared');
CREATE INDEX ext_requests_due_ix
    ON ext_requests (installation_id, restore_epoch, available_at, package_id)
    WHERE stage IN ('requested', 'claimed', 'verified', 'prepared');
```

## 3. `packages/forms` (`flexcms/forms:tenant`)

```sql
CREATE TABLE frm_forms (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    handle          varchar(96) COLLATE "C" NOT NULL,
    title           varchar(160) NOT NULL,
    schema_json     jsonb NOT NULL,
    retention_days  integer NOT NULL DEFAULT 90,
    notify_config   jsonb NOT NULL DEFAULT '{}'::jsonb,
    webhook_event   varchar(96) NULL,
    is_active       boolean NOT NULL DEFAULT true,
    version         bigint NOT NULL DEFAULT 1,
    CONSTRAINT frm_forms_uq UNIQUE (installation_id, site_id, handle),
    CONSTRAINT frm_forms_ck CHECK (retention_days BETWEEN 1 AND 3650)
);

CREATE TABLE frm_submissions (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    form_id         uuid NOT NULL REFERENCES frm_forms (id) ON DELETE RESTRICT,
    sender_hash     char(64) NOT NULL,
    operation_key   varchar(64) COLLATE "C" NOT NULL,
    input_hash      char(64) NOT NULL,
    payload_json    jsonb NOT NULL,
    status          varchar(16) NOT NULL DEFAULT 'new',
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT frm_submissions_idem_uq UNIQUE (installation_id, site_id, form_id, sender_hash, operation_key),
    CONSTRAINT frm_submissions_ck CHECK (status IN ('new', 'read', 'archived', 'spam'))
);
```

## 4. `products/chat` (`flexchat/chat:tenant`)

```sql
CREATE TABLE cht_site_spaces (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    account_id      varchar(128) COLLATE "C" NOT NULL,
    site_id         uuid NOT NULL,
    space_key       varchar(64) COLLATE "C" NOT NULL,
    chatom_space_id varchar(128) COLLATE "C" NOT NULL,
    subject_type    varchar(64) COLLATE "C" NOT NULL DEFAULT '',
    subject_id      varchar(128) COLLATE "C" NOT NULL DEFAULT '',
    status          varchar(16) NOT NULL DEFAULT 'active',
    created_at      timestamptz(6) NOT NULL,
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT cht_site_spaces_subject_uq UNIQUE (installation_id, site_id, subject_type, subject_id),
    CONSTRAINT cht_site_spaces_ck CHECK (status IN ('active', 'archived') AND chatom_space_id <> '')
);
CREATE INDEX cht_site_spaces_tenant_ix ON cht_site_spaces (installation_id, account_id, site_id);
```

*(Баг текущего кода: `SiteSpaceRepository::bindSpace()` забывал передавать NOT NULL колонки `id` и `chatom_space_id` — фиксится в [P10](../../phases/P10.md).)*

## 5. `packages/migrate` (`flexcms/migrate:tenant`)

```sql
CREATE TABLE mig_jobs (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    source_kind     varchar(32) COLLATE "C" NOT NULL,
    direction       varchar(16) NOT NULL,
    status          varchar(16) NOT NULL,
    bundle_digest   char(64) NULL,
    stats_json      jsonb NOT NULL DEFAULT '{}'::jsonb,
    error_code      varchar(64) NULL,
    started_by      uuid NOT NULL,
    created_at      timestamptz(6) NOT NULL,
    finished_at     timestamptz(6) NULL,
    CONSTRAINT mig_jobs_ck CHECK (
        source_kind IN ('site_bundle_v2', 'wordpress_wxr', 'bitrix', 'commerceml_1c')
        AND direction IN ('import', 'export')
        AND status IN ('pending', 'running', 'completed', 'failed', 'cancelled')
    )
);

CREATE TABLE mig_cursors (
    job_id          uuid NOT NULL REFERENCES mig_jobs (id) ON DELETE CASCADE,
    entity_kind     varchar(64) COLLATE "C" NOT NULL,
    external_id     varchar(191) COLLATE "C" NOT NULL,
    local_id        varchar(191) COLLATE "C" NOT NULL,
    payload_hash    char(64) NOT NULL,
    migrated_at     timestamptz(6) NOT NULL,
    CONSTRAINT mig_cursors_pk PRIMARY KEY (job_id, entity_kind, external_id)
);
```
