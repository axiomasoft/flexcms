# Предзапускной аудит репозиториев `flexcms` и `flexcrm` (v3.1 — после 6 ревью Opus 5.5)

Дата среза: `2026-12-30`. Все факты проверены напрямую по исходникам, манифестам и результатам **6 прицельных ревью Claude Opus 5.5 (High)**.

## 1. Базовые срезы репозиториев

| Репозиторий | Путь | Текущая ветка | HEAD SHA | Статус |
|---|---|---|---|---|
| `flexcms` | `./` | `chore/sync-vaulter-azguard` (`main` = `e3317b55`) | `ee7a0a2e` | `platform-architecture` P01–P12 выполнены + PR #3 + синк `vaulter`/`azguard` |
| `flexcrm` | `../flexcrm` | `main` | `ff5f24b9` | 45/79 карточек `plan/crm-func` приняты; C12–C16b и S09 закрыты |

## 2. Матрица расхождений рантаймов и инструментов

| Параметр | `flexcms` | `flexcrm` | Решение в плане |
|---|---|---|---|
| PHP | `>=8.5 <8.7` (`flexcms-t01:p1`, PHP 8.5.13) | `~8.6.0` / `^8.6` | Единый контракт `>=8.5 <8.7`, PHPStan `phpVersion: 80500` в `core/*` (`Q01`) |
| PostgreSQL | PG 17 | PG 19 (`pgvector/pgvector:pg19`) | **Единый переносимый PG 17+ SQL** в `WireCommandStore` (без `PgServerVersion`!); в `FlexCRM`/`Box` — PG 19 (`S07`) |
| Laravel / UI | Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0` | Laravel `^13.44`, Nuxt `4.7.1` + Vue `3.6` + Naive UI | Двухуровневый AdminKit: `core/panels` (общий) + `core/admin-kit` (Filament 5) |
| HTTP / Pooler | PHP-FPM (`pm.max_requests = 500`), PgBouncer-safe | `pm.max_requests = 1`, `octane_forbidden = true` | `strictBackendAffinity` в `TenantSqlTransaction`; `Box` держит `pm.max_requests = 1` по умолчанию |
| Изоляция | `IsolationMode::Single` (0 RLS) | DB-per-account + `ENABLE/FORCE` InitPlan RLS + Ed25519 `tenant_binding` | `Box` сохраняет `ENABLE/FORCE` RLS + самоподписанный `tenant_binding` |

## 3. Матрица расхождений вендоров (`extra/vendors/*` vs `.private-vendor/*`)

| Вендор | `flexcms/extra/manifest.json` | `~/projects/packages/<name>` | `flexcrm/.private-vendor/<name>` | Решение |
|---|---|---|---|---|
| `packman` | `0.1.4` @ `22c62dbb` (имена `packman/*`) | `HEAD` @ `909b7472` | `909b7472` (`axiomasoft/packman*`, 7 шт.) | Опубликовать `22c62dbb` в upstream (`UR-01`), убрать `rewrite.packages`, выровнять обе системы |
| `tenant` | `1.0.0` @ `6f29e3f6` (`php/*`) | `HEAD` @ `6f29e3f6` | `d68d86d` (35 коммитов позади, `packages/*`) | Синк `flexcrm` на `6f29e3f6` (`php/*`, `UR-02`, `P10`) |
| `azguard` | `2.0.0` @ `f8357d26` | `HEAD` @ `f8357d26` | `9b03ad1` (без `filament`) | Синк `flexcrm` на `f8357d26` (`UR-03`, `P10`) |
| `vaulter` | `1.0.0` @ `5fac0d63` | актуальный HEAD | устаревший pin | Выровнять на общий SHA (`P10`) |
| `chatom` | `1.0.0` @ `1c2b8683` | актуальный HEAD | `apps/messenger` `^1.0` | **Остаётся в `flexcms/extra/vendors/`** (решение владельца); выровнять SHA в `P10` |
| `themeply` (npm) | `@themeply/css` @ `cd643b99` | `HEAD` @ `dbb1817` | 6 `@themeply/*` @ `dbb1817` | Выровнять `flexcms` на `dbb1817` (`UR-04`) |
| `commerz` | `0.1.20261226` @ `3362217d` | upstream `commerz` | `apps/{central,crm}` @ `0.1.0` | Уходит из `flexcms/extra/vendors/` в `flexstore` (`P09`); выровнять `crm` в `P10` |
| `corex` | Поглощён из `0ac54804` | `0ac54804` (устарел) | `"conflict": {"axiomasoft/corex": "*"}` | Упразднить; `flexcrm` подключает подписанный `type: "artifact"` `platform-dist` |

## 4. Ключевые находки 6 ревью Claude Opus 5.5 (все закрыты в плане v3.1)

| Срез | Главные закрытые дефекты |
|---|---|
| **Opus #1** (Онтология, Identity, DDL 01) | Реальное имя constraint `sys_settings_scope_ck` (не `sys_settings_scope_type_check`), `'global'` вместо `'system'`, несовместимые `users` → `tnt_user_profiles`, удаление межмодульных FK `customers_site_fk`/`users_department_fk`, добавление `ExecutionContext::$appId` и `site_sites.app_id`, переименование `core/core → core/foundation` и `app_apps → rt_apps`, `corex_*` → `scp_*/srch_*/xfer_*/intl_*`, `extra.flexcms.layer` |
| **Opus #2** (Шасси, Wire, Outbox, Bus) | Единый PG 17+ SQL без `PgServerVersion`, `strictBackendAffinity` для PgBouncer, `<app>_wire_commands` + RLS + TTL, единый `OperationPipeline` + `OperationContext` + `BusInTransactionGuard`, усиление `ClassicOutboxDriver` (lease/ordering/`sys_outbox_receipts`) и `integration.intents` (`lease_epoch`), переименование SDK `ModuleManifest → ModuleContract` и `appSlot → homeApp`, 4 блокера `AppBootstrap` для `Classic` |
| **Opus #3** (AdminKit, Panels, Slots, Settings) | Контракт `FormSlotHandler` (`Atomic\|Outbox`) + привязка SEO к ревизиям, ленивый `NavTarget::page()`, эволюция существующего `SlotContribution`, фикс `PanelContributionRegistry` (мульти-провайдер, `panelId`, `canAccess()`), 5 исправлений безопасности `CascadeSettingsStore` (XChaCha20 `$enc`, `forGuest`, merged 64KB, `forget()`, `expectedVersion`), `seo.titleTemplate`, `renderHook(HEAD_END)` + SRI + `bootstrap/cache/flex-admin-assets.php`, точный путь `packages/media/src/Filament/Components/MediaPickerField.php` |
| **Opus #4** (Вынос репо, Signed Dist, Вендоры) | Критический split-brain `packman/*` vs `axiomasoft/packman*`, поломка `type: "artifact"` без `"version"` внутри zip, упаковка `packages/*` вместе с `core/*`, `git archive` + `build → sign` + `trust/keys.json`, безопасный `git filter-repo` + `docs/extraction-receipts/*.json`, ранняя чистка `SetupSchemaCommand.php:166-169` в `P03` |
| **Opus #5** (FlexCRM, Box, Gate, Sites) | Реальные имена схем `cells.json`, конфликт `commerz-subscriptions` и `integration` → `BoxControlPlane`, сохранение подписи `tenant_binding` и `ENABLE+FORCE` RLS, `profiles.json` + `gate --profile=box`, `SET LOCAL ROLE` в `LocalOperationExecutor`, `bridge-sites-flexcms`, `modules/crm/Sdk`, закрытие всех пропусков `writeSet` в `P10`–`P13` |
| **Opus #6** (Фазы, Манифесты, Супервизор) | `vendorDeletions` + `vendorSyncAllowed` для `P01`/`P09`, `--no-renames --name-status`, реальный запуск `qaSuites` в `gate --run-acceptance`, сохранение `artifacts` между фазами, отказ от `cp -al vendor`, абсолютные пути для `flexcrm` worktrees, фикс `--resume`, `last JSON` парсинг `review`, `! git grep -n` (вместо pipefail-небезопасного grep), `baseRef`/`baseSha`, detached read-only sibling worktrees, фикс `match_writeset` (`removeprefix` + regex) |
