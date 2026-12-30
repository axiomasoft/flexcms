# K03: `AppDescriptor`, `site_sites.app_id` и каскад настроек `global`

- **Версия:** 1.1 · **Владелец:** `flexcms/runtime`, `flexcms/site`, `flexcms/foundation` · **ADR:** [ADR-001](../../adr/ADR-001-five-entity-ontology-and-app-vs-site.md), [ADR-006](../../adr/ADR-006-typed-app-and-module-settings-cascade-dto.md)
- **Фазы:** [P05](../../phases/P05.md), [P12](../../phases/P12.md) · **Маршруты:** [J02](../../journeys/J02-app-and-site-scope-isolation.md)

## 1. Реальная связь `App → 1..N Sites`
1. `rt_apps` (`installation_id, app_id PK, slug, title, isolation_mode, schema_version, is_active, version`) — `topology` задаётся глобально в `bootstrap/cache/flex-topology.php`.
2. `rt_app_module_bindings` имеет композитный FK `(installation_id, app_id) → rt_apps`.
3. `ExecutionContext` содержит обязательный `public string $appId`.
4. `site_sites` содержит `app_id uuid NOT NULL` (без межмодульного FK). Порядок маршрутизации: **Host → App → Site → `421 Misdirected Request`**.

## 2. Настройки (`sys_settings_scope_ck` + `XChaCha20-Poly1305`)
- Верхний уровень каскада — **`global`** (CMS: `global → tenant → app → site`; CRM: `global → plan_app → account → company → department → active_role → user`).
- Не-UUID скоупы поддерживаются через `scope_key varchar(128) COLLATE "C"`.
- Флаги `x-flex-secret` / `x-flex-levels` / `public_safe` берутся **строго из `SettingsSchemaRegistry`**.
- Секреты шифруются конвертом `{"$enc":"xchacha20poly1305",...}` с AAD; `CHECK (NOT (is_secret AND autoload))`.
- `forGuest` применяется **после** резолва эффективного значения; autoload-бюджет 64 КБ считается по `octet_length` объединённого payload под advisory xact lock; `envLocked` читается из `config/*.php`.
