# DDL 03: `ext_scope_grants`, `packages/seo` и `packages/bundle`

> Владельцы: `core/extensions` (`P03`), `packages/seo` (`P07`), `packages/bundle` (`P08`).

```sql
-- Обобщение ext_site_grants -> ext_scope_grants (P03)
CREATE TABLE ext_scope_grants (
    installation_id uuid NOT NULL,
    scope_type      varchar(32) COLLATE "C" NOT NULL,
    scope_id        varchar(64) COLLATE "C" NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    version         varchar(32) COLLATE "C" NOT NULL,
    is_enabled      boolean NOT NULL DEFAULT true,
    granted_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    revoked_at      timestamptz(6),
    PRIMARY KEY (installation_id, scope_type, scope_id, package_id),
    CONSTRAINT ext_scope_grants_scope_type_ck CHECK ((scope_type ~ '^[a-z][a-z0-9_]{1,31}$') IS TRUE)
);

-- Встроенный изолированный packages/seo (P07): привязка к ревизии/релизу!
CREATE TABLE seo_meta_revisions (
    installation_id uuid NOT NULL,
    entity_type     varchar(64) COLLATE "C" NOT NULL,
    entity_id       uuid NOT NULL,
    revision_id     uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    meta_title      varchar(200),
    meta_description text,
    canonical_url   varchar(512),
    og_image_id     uuid,
    robots          varchar(64) COLLATE "C",
    version         bigint NOT NULL DEFAULT 1,
    updated_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (entity_type, entity_id, revision_id, locale)
);

CREATE TABLE seo_redirects_extra (
    installation_id uuid NOT NULL,
    redirect_id     uuid PRIMARY KEY,
    site_id         uuid NOT NULL,
    source_path     varchar(512) COLLATE "C" NOT NULL,
    target_url      varchar(512) COLLATE "C" NOT NULL,
    status_code     smallint NOT NULL DEFAULT 301,
    version         bigint NOT NULL DEFAULT 1,
    CONSTRAINT seo_redirects_status_ck CHECK ((status_code IN (301, 302, 307, 308, 410)) IS TRUE)
);

-- Чистые таблицы SiteBundle v2 (packages/bundle, P08)
CREATE TABLE bnd_jobs (
    job_id          uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    direction       varchar(16) COLLATE "C" NOT NULL,
    bundle_sha256   char(64) COLLATE "C",
    status          varchar(24) COLLATE "C" NOT NULL,
    report          jsonb,
    created_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    finished_at     timestamptz(6),
    CONSTRAINT bnd_jobs_dir_ck CHECK ((direction IN ('export', 'import')) IS TRUE),
    CONSTRAINT bnd_jobs_status_ck CHECK ((status IN ('queued', 'running', 'completed', 'failed')) IS TRUE)
);

CREATE TABLE bnd_cursors (
    job_id     uuid NOT NULL REFERENCES bnd_jobs (job_id) ON DELETE CASCADE,
    section    varchar(32) COLLATE "C" NOT NULL,
    cursor_key varchar(256) COLLATE "C" NOT NULL,
    updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (job_id, section)
);
```
