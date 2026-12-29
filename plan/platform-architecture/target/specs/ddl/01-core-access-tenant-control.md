# DDL 01: `control` DB, `AzGuard`, `tenant/postgres` и таблицы `core/*`

> Владельцы и `SchemaSet`: [../ownership.md](../ownership.md). В этом файле показан DDL для **новых/расширяемых** объектов `core/*` и опорные структуры контрольного кластера. Существующие таблицы read-only вендоров (`azg_*`, `tenant_pg_*`, `v_*`) устанавливаются их собственными `SchemaSet` без модификации.

## 1. Контрольный кластер (`connection: 'control'`, `SchemaScope::Dedicated`)

Устанавливается исключительно обёрткой `ScopeControlSchema::install($control)` (не на основной БД!).

| Таблица | Ключ и критические колонки | Инвариант |
|---|---|---|
| `corex_scope_routes` | PK `(deployment_id, account_id)`; `binding_id`, `binding_generation bigint`, `account_incarnation`, `restore_epoch char(64)`, `used_epochs jsonb`, `module_closures jsonb`, `mode`, `control_revision bigint` | `used_epochs` никогда не откатывается при PITR основной БД; проверка кластера через `pg_control_system()` против `shared/proofs/topology.json` |
| `corex_scope_tickets` | PK `ticket_id uuid`; UQ `(deployment_id, account_id, operation_id, attempt)`; `binding_id`, `binding_generation`, `restore_epoch`, `state`, `provider_identity`, `scope jsonb`, `module_targets jsonb` | Уникальность попытки действует даже при `provider_identity IS NULL`; для `drain()` запрещены `outstanding`/`unknown`/`conflicting` |
| `corex_provider_observations` | PK `id uuid`; FK `ticket_id → corex_scope_tickets` RESTRICT; `kind`, `reference`, `observer`, `observed_at timestamptz(6)` | IX `(ticket_id, observed_at)` |

## 2. Новые и ключевые таблицы `core/core` (`corex/core:tenant`)

```sql
-- Внетранзакционные арендуемые блокировки жизненного цикла (для CONCURRENTLY и долгих задач)
CREATE TABLE sys_lifecycle_locks (
    lock_key       varchar(191) COLLATE "C" PRIMARY KEY,
    owner_token    uuid NOT NULL,
    operation      varchar(64) NOT NULL,
    acquired_at    timestamptz(6) NOT NULL,
    lease_until    timestamptz(6) NOT NULL,
    heartbeat_at   timestamptz(6) NOT NULL,
    meta           jsonb NOT NULL DEFAULT '{}'::jsonb,
    CONSTRAINT sys_lifecycle_locks_ck CHECK (
        lock_key <> '' AND operation <> ''
        AND lease_until > acquired_at
        AND (jsonb_typeof(meta) = 'object') IS TRUE
    )
);
CREATE INDEX sys_lifecycle_locks_lease_ix ON sys_lifecycle_locks (lease_until);

-- Каскад настроек (global -> tenant -> site) с контролем autoload <= 64 КБ и public_safe
CREATE TABLE sys_settings (
    id             uuid PRIMARY KEY,
    tenant_id      uuid NULL,
    scope_type     varchar(32) COLLATE "C" NOT NULL DEFAULT 'global',
    scope_id       uuid NULL,
    namespace      varchar(64) COLLATE "C" NOT NULL,
    setting_key    varchar(128) COLLATE "C" NOT NULL,
    value_json     jsonb NOT NULL,
    is_secret      boolean NOT NULL DEFAULT false,
    public_safe    boolean NOT NULL DEFAULT false,
    autoload       boolean NOT NULL DEFAULT false,
    version        bigint NOT NULL DEFAULT 1,
    updated_at     timestamptz(6) NOT NULL,
    CONSTRAINT sys_settings_scope_ck CHECK (
        scope_type IN ('global', 'tenant', 'site')
        AND (scope_type = 'global' AND tenant_id IS NULL AND scope_id IS NULL)
         OR (scope_type = 'tenant' AND tenant_id IS NOT NULL AND scope_id IS NULL)
         OR (scope_type = 'site'   AND tenant_id IS NOT NULL AND scope_id IS NOT NULL)
    ),
    CONSTRAINT sys_settings_secret_ck CHECK (NOT (is_secret AND public_safe))
);
CREATE UNIQUE INDEX sys_settings_key_uq
    ON sys_settings (
        COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid),
        scope_type,
        COALESCE(scope_id,  '00000000-0000-0000-0000-000000000000'::uuid),
        namespace,
        setting_key
    );
CREATE INDEX sys_settings_autoload_ix
    ON sys_settings (tenant_id, scope_type, scope_id)
    WHERE autoload IS TRUE;
```

**Критический SQL захвата `sys_lifecycle_locks` (без гонок):**
```sql
INSERT INTO sys_lifecycle_locks (lock_key, owner_token, operation, acquired_at, lease_until, heartbeat_at)
VALUES (:key, :token, :op, clock_timestamp(), clock_timestamp() + make_interval(secs => :ttl), clock_timestamp())
ON CONFLICT (lock_key) DO UPDATE
   SET owner_token  = EXCLUDED.owner_token,
       operation    = EXCLUDED.operation,
       acquired_at  = EXCLUDED.acquired_at,
       lease_until  = EXCLUDED.lease_until,
       heartbeat_at = EXCLUDED.heartbeat_at
 WHERE sys_lifecycle_locks.lease_until <= clock_timestamp()
RETURNING lock_key, owner_token, lease_until;
```

## 3. Расширения остальных таблиц `core/*`

### 3.1 `core/operations` (`corex/operations:tenant`)
- `sys_api_idempotency`: добавить/закрепить `scope_id uuid`, `request_hash char(64)`, `state ('in_progress' | 'completed')`, `http_status smallint`, `response_headers jsonb`, `response_body jsonb`, `locked_until timestamptz(6)`, `expires_at timestamptz(6)`.
- Уникальный ключ: `(tenant_id, scope_id, principal_key, operation_id, idempotency_key)`.
- **IETF draft-09:** `in_progress` с `locked_until > clock_timestamp()` → `409 idempotency_in_progress`; `completed` с другим `request_hash` → `422 idempotency_payload_mismatch`.

### 3.2 `core/custom-fields` (`corex/custom-fields:tenant`)
- В `sys_attribute_documents` и `sys_attribute_definitions`: обязательные `scope_id uuid`, `visibility varchar(16) CHECK (visibility IN ('public','internal','admin_only','secret'))`, `searchable boolean DEFAULT false`.
- Обязательный индекс PG 17:
```sql
CREATE INDEX sys_attribute_documents_data_gin
    ON sys_attribute_documents USING gin (values_json jsonb_path_ops);
```

### 3.3 `core/workflow` (`corex/workflow:tenant`)
```sql
CREATE TABLE sys_workflow_approvals (
    id                 uuid PRIMARY KEY,
    installation_id    uuid NOT NULL,
    scope_type         varchar(32) COLLATE "C" NOT NULL,
    scope_id           uuid NOT NULL,
    batch_key          varchar(128) COLLATE "C" NOT NULL,
    status             varchar(16) NOT NULL,
    requested_by       uuid NOT NULL,
    agent_client_id    varchar(128) NULL,
    decided_by         uuid NULL,
    elicitation_token  char(64) NULL,
    payload_hash       char(64) NOT NULL,
    items              jsonb NOT NULL,
    expires_at         timestamptz(6) NOT NULL,
    created_at         timestamptz(6) NOT NULL,
    decided_at         timestamptz(6) NULL,
    CONSTRAINT sys_workflow_approvals_ck CHECK (
        status IN ('pending', 'approved', 'rejected', 'expired')
        AND payload_hash ~ '^[0-9a-f]{64}$'
        AND (jsonb_typeof(items) = 'array') IS TRUE
        AND (status = 'pending' OR decided_at IS NOT NULL)
    )
);
CREATE UNIQUE INDEX sys_workflow_approvals_batch_uq
    ON sys_workflow_approvals (installation_id, scope_type, scope_id, batch_key);
CREATE INDEX sys_workflow_approvals_pending_ix
    ON sys_workflow_approvals (installation_id, scope_id, expires_at)
    WHERE status = 'pending';
```

### 3.4 `core/search`, `core/notifications`, `core/webhooks`, `core/import-export`, `core/scheduler`, `core/tenancy`
- **`core/search` (`corex_search_*`)**: во всех документах/задачах добавить `scope_id uuid`, `locale varchar(16)`, `visibility varchar(16)`.
- **`core/notifications` (`ntf_*`)**: `scope_id uuid` + IX `(scope_id, recipient_id, read_at)`.
- **`core/webhooks` (`sys_api_webhook_*`)**: `scope_id uuid`, `signing_secret_id`, `circuit_state ('closed'|'open'|'half_open')`, `consecutive_failures integer`, `open_until timestamptz(6)`.
- **`core/import-export` (`corex_transfer_*`, `corex_export_*`)**: `scope_id uuid`, `field_visibility_profile varchar(64)`.
- **`core/scheduler` (`sys_wakeup_requests`)**: без изменений схемы; работает поверх `corex/core` outbox.
- **`core/tenancy` (`root_*`, `wsp_*`, `tnt_*`)**: используется **только** в SaaS-профиле с `tenant/postgres`; в `single_site`/`multi_site` не мигрируется и не загружается.

### 3.5 `sys_audit_log` (двухидентификаторный аудит AI-агентов)
- Обязательные колонки для операций `PrincipalKind::AiAgent`: `agent_client_id varchar(128) NULL`, `delegating_user_id uuid NULL`, `CHECK ((actor_kind = 'ai_agent') = (agent_client_id IS NOT NULL AND delegating_user_id IS NOT NULL))`.

## 4. `tenant/postgres` (SaaS per-tenant изоляция, решение A4)

- Все 8 таблиц `tenant_pg_*` ставятся штатным `tenant/postgres:tenant-postgres` (`Central`).
- Каждая выделенная БД/схема тенанта обязана содержать `public.tenant_binding` (проверяется `RuntimePostgresBindingVerifier` по Ed25519 маршруту без запросов к центральному каталогу).
- `SchemaSearchPath` всегда принудительно помещает `pg_temp` последним в списке схем.
