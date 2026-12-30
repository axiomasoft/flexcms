# DDL 01: `rt_apps`, `core/identity`, `tnt_user_profiles` и `sys_settings` (v3.2)

> Владельцы: `core/runtime` (`rt_*`), `core/identity` (`users`, `customers`, `sessions`), `core/tenancy` (`tnt_user_profiles`), `core/foundation` (`sys_settings`). Фазы `P03`, `P05`.

```sql
-- core/runtime (P05): topology задаётся глобально в bootstrap/cache/flex-topology.php!
-- slug ограничен 48 символами (совместимость с DNS и префиксом таблицы <wire_prefix>_wire_commands <= 49 символов).
CREATE TABLE rt_apps (
    installation_id uuid NOT NULL,
    app_id          uuid PRIMARY KEY,
    slug            varchar(48) COLLATE "C" NOT NULL,
    wire_prefix     text COLLATE "C" GENERATED ALWAYS AS (replace(slug, '-', '_')) STORED,
    title           varchar(200) NOT NULL,
    isolation_mode  varchar(16) COLLATE "C" NOT NULL,
    schema_version  integer NOT NULL DEFAULT 1,
    is_active       boolean NOT NULL DEFAULT true,
    version         bigint NOT NULL DEFAULT 1,
    created_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT rt_apps_inst_app_uq UNIQUE (installation_id, app_id),
    CONSTRAINT rt_apps_slug_uq UNIQUE (installation_id, slug),
    CONSTRAINT rt_apps_wire_prefix_uq UNIQUE (installation_id, wire_prefix),
    CONSTRAINT rt_apps_slug_ck CHECK ((slug ~ '^[a-z](?:[a-z0-9]|-(?=[a-z0-9])){1,47}$') IS TRUE),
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

-- packages/site (P05): 5-шаговая безопасная backfill-миграция без межмодульного FK
-- 1) INSERT INTO rt_apps (installation_id, app_id, slug, title, isolation_mode)
--    SELECT DISTINCT installation_id, uuidv5(installation_id, 'default'), 'site', 'Default Site App', 'single'
--    FROM site_sites ON CONFLICT (installation_id, slug) DO NOTHING;
-- 2) ALTER TABLE site_sites ADD COLUMN app_id uuid NULL;
-- 3) UPDATE site_sites s SET app_id = a.app_id FROM rt_apps a
--    WHERE a.installation_id = s.installation_id AND a.slug = 'site' AND s.app_id IS NULL;
-- 4) ALTER TABLE site_sites ALTER COLUMN app_id SET NOT NULL;
-- 5) CREATE INDEX site_sites_app_ix ON site_sites (installation_id, app_id);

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
-- Перед добавлением sys_settings_no_secret_autoload_ck чистим существующие строки!
ALTER TABLE sys_settings
    ADD COLUMN IF NOT EXISTS schema_version integer NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS scope_key varchar(128) COLLATE "C";

UPDATE sys_settings SET autoload = false WHERE is_secret AND autoload;

ALTER TABLE sys_settings
    DROP CONSTRAINT sys_settings_scope_ck;

ALTER TABLE sys_settings
    ADD CONSTRAINT sys_settings_scope_ck CHECK (
        (
            (scope_type = 'global' AND tenant_id IS NULL AND scope_id IS NULL AND scope_key IS NULL)
            OR (scope_type = 'tenant' AND tenant_id IS NOT NULL AND scope_id IS NULL AND scope_key IS NULL)
            OR (scope_type NOT IN ('global', 'tenant')
                AND scope_type ~ '^[a-z][a-z0-9_]{1,31}$'
                AND tenant_id IS NOT NULL
                AND num_nonnulls(scope_id, scope_key) = 1)
        ) IS TRUE
    ),
    ADD CONSTRAINT sys_settings_no_secret_autoload_ck CHECK ((NOT (is_secret AND autoload)) IS TRUE);

-- Пересборка уникального индекса с COALESCE(scope_key, '') (и совпадающий ON CONFLICT в CascadeSettingsStore!)
DROP INDEX IF EXISTS sys_settings_key_uq;
CREATE UNIQUE INDEX sys_settings_key_uq
    ON sys_settings (COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid), scope_type, COALESCE(scope_id::text, ''), COALESCE(scope_key, ''), namespace, key);
```

## `core/identity` (`P03`)
- **`users`:** единственный создатель (удалить дубль из `packages/site/database/migrations/2026_12_16_000030_create_site_tables.php:97-139` и `core/tenancy/database/migrations/tenant/2026_10_01_020200_create_users.php`). `installation_id uuid NOT NULL`, `id uuid PK`, `name varchar NOT NULL`, `email varchar(191) COLLATE "C" NOT NULL CHECK (email = lower(email))`, `password varchar NULL`, `mfa_secret`, `mfa_confirmed_at`, `is_active`, `version`, `revoked_at`, timestamps. Без межмодульного FK `users_department_fk`.
- **`customers`:** единственный создатель (`core/identity`). `installation_id uuid NOT NULL`, `scope_type varchar(32) COLLATE "C" NOT NULL`, `scope_id uuid NOT NULL`, `id uuid PK`, `name varchar NOT NULL`, `email`, `UNIQUE (installation_id, scope_type, scope_id, email)`, backfill `UPDATE customers SET scope_type='site', scope_id=site_id`. Без межмодульного FK `customers_site_fk`.
- **`sessions`:** перенесена из `core/tenancy`.
- **Порядок миграций `identity → tenancy`:** задаётся через `prerequisiteSets: ['flexcms/identity:tenant']` на tenant SchemaSet модуля `flexcms/tenancy` (НЕ через редактирование `SchemaGroupExecutor`!).
