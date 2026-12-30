# DDL 01: `rt_apps`, `core/identity`, `tnt_user_profiles` и `sys_settings`

> Владельцы: `core/runtime` (`rt_*`), `core/identity` (`users`, `customers`, `sessions`), `core/tenancy` (`tnt_user_profiles`), `core/foundation` (`sys_settings`). Фазы `P03`, `P05`.

```sql
-- core/runtime (P05): topology задаётся глобально в bootstrap/cache/flex-topology.php!
CREATE TABLE rt_apps (
    installation_id uuid NOT NULL,
    app_id          uuid PRIMARY KEY,
    slug            varchar(64) COLLATE "C" NOT NULL,
    title           varchar(200) NOT NULL,
    isolation_mode  varchar(16) COLLATE "C" NOT NULL,
    schema_version  integer NOT NULL DEFAULT 1,
    is_active       boolean NOT NULL DEFAULT true,
    version         bigint NOT NULL DEFAULT 1,
    created_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT rt_apps_inst_app_uq UNIQUE (installation_id, app_id),
    CONSTRAINT rt_apps_slug_uq UNIQUE (installation_id, slug),
    CONSTRAINT rt_apps_slug_ck CHECK ((slug ~ '^[a-z][a-z0-9-]{1,63}$') IS TRUE),
    CONSTRAINT rt_apps_isolation_ck CHECK ((isolation_mode IN ('single', 'tenant')) IS TRUE),
    CONSTRAINT rt_apps_version_ck CHECK ((version >= 1) IS TRUE)
);

CREATE TABLE rt_app_module_bindings (
    installation_id uuid NOT NULL,
    app_id          uuid NOT NULL,
    module_id       varchar(128) COLLATE "C" NOT NULL,
    state           varchar(24) COLLATE "C" NOT NULL,
    config_revision bigint NOT NULL DEFAULT 1,
    updated_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (app_id, module_id),
    CONSTRAINT rt_amb_parent_fk FOREIGN KEY (installation_id, app_id)
        REFERENCES rt_apps (installation_id, app_id) ON DELETE CASCADE,
    CONSTRAINT rt_amb_state_ck CHECK ((state IN ('enabled', 'disabled', 'degraded')) IS TRUE)
);

-- packages/site (P05): явная связь Site -> App без межмодульного FK
ALTER TABLE site_sites
    ADD COLUMN app_id uuid NOT NULL;

-- core/tenancy (P03): расширение пользователя SaaS вместо коллизии с users
CREATE TABLE tnt_user_profiles (
    user_id                     uuid PRIMARY KEY,
    phone                       varchar(32) COLLATE "C",
    locale                      varchar(16) COLLATE "C" NOT NULL DEFAULT 'ru',
    department_id               uuid,
    settings                    jsonb NOT NULL DEFAULT '{}'::jsonb,
    last_login_at               timestamptz(6),
    identity_source_updated_at  timestamptz(6),
    synced_at                   timestamptz(6),
    deleted_at                  timestamptz(6)
);

-- core/foundation (P05, single writer sys_settings):
-- Удаляем РЕАЛЬНЫЙ constraint sys_settings_scope_ck (НЕ sys_settings_scope_type_check!).
-- sys_settings_secret_ck уже существует — дубликат НЕ создаём; is_encrypted НЕ добавляем.
ALTER TABLE sys_settings
    ADD COLUMN IF NOT EXISTS schema_version integer NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS scope_key varchar(128) COLLATE "C";

ALTER TABLE sys_settings
    DROP CONSTRAINT sys_settings_scope_ck;

ALTER TABLE sys_settings
    ADD CONSTRAINT sys_settings_scope_ck CHECK (
        ((scope_type = 'global' AND tenant_id IS NULL AND scope_key IS NULL)
         OR (scope_type <> 'global' AND scope_type ~ '^[a-z][a-z0-9_]{1,31}$' AND tenant_id IS NOT NULL)) IS TRUE
    ),
    ADD CONSTRAINT sys_settings_no_secret_autoload_ck CHECK ((NOT (is_secret AND autoload)) IS TRUE);
```

## `core/identity` (`P03`)
- **`users`:** `installation_id uuid NOT NULL`, `id uuid PK`, `name varchar NOT NULL`, `email varchar(191) COLLATE "C" NOT NULL CHECK (email = lower(email))`, `password varchar NULL` (nullable для SSO sync!), `mfa_secret`, `mfa_confirmed_at`, `is_active`, `version`, `revoked_at`, timestamps. Без межмодульного FK `users_department_fk`.
- **`customers`:** `installation_id uuid NOT NULL`, `scope_type varchar(32) COLLATE "C" NOT NULL`, `scope_id uuid NOT NULL`, `id uuid PK`, `name varchar NOT NULL`, `email`, `UNIQUE (installation_id, scope_type, scope_id, email)`, backfill `UPDATE customers SET scope_type='site', scope_id=site_id`. Без межмодульного FK `customers_site_fk`.
- **`sessions`:** перенесена из `core/tenancy`.
- Удаляется дубль: `core/tenancy/database/migrations/tenant/2026_10_01_020200_create_users.php` (точный путь с `/tenant/`!).
