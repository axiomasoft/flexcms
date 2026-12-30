# Единый глоссарий экосистемы `FlexCMS + FlexCRM` (v3)

Канонический словарь для кода PHP 8.5/8.6, миграций PG 17/19, контрактов API/Wire/MCP, Filament 5 AdminKit, Nuxt 4 SPA и документации.

## 1. Онтология 5 базовых сущностей

| Сущность | Определение | Где живёт | Хранит таблицы? |
|---|---|---|---|
| **`App`** (`AppDescriptor`, `AppId`) | Развёртываемая поверхность запуска (Laravel composition root) с модулями, маршрутами, guards и `AppSettingsDto` | `app/` (`classic`), `apps/<slug>/` (`modular-box` / `distributed`) | Да: `rt_apps`, `rt_app_module_bindings` (единый владелец `core/runtime`) |
| **`Site`** (`SiteRef`, `SiteSettingsDto`) | CMS-канал публичной веб-доставки (домен, локали, тема, релизный указатель), принадлежащий одному `App` (`site_sites.app_id`) | `packages/site` (`ScopeDimension($tenantId, 'site', $siteId)`) | Да: `site_groups`, `site_sites`, `site_bindings` |
| **`Module`** (`ModuleDefinition` + `ModuleContract`) | Изолированный доменный блок с собственными таблицами, операциями, правами, настройками, событиями и UI-вкладами | `core/*`, `packages/*`, `modules/<cell>/<Name>/`, Composer-пакеты (`flexstore/*`) | Да (правило **один владелец на каждую таблицу**) |
| **`Component`** | Переиспользуемая типизированная UI-единица без своих таблиц (3 подтипа: `SsrBlock`, `AdminWidget`, `SpaPlacement`) | `packages/blocks`, `core/admin-kit`, `<module>/blocks/`, `frontend/app/components/` | **Нет** |
| **`Package`** | Любая Composer-библиотека (ядро, вендор, сторонний пакет Packagist) | `core/*`, `packages/*`, `extra/vendors/*`, `vendor/*` | Не обязательно |

> **Примечание по именованию:** в коде избегаем перегруженного слова `App` (папка `app/`, `App\*`, хелпер `app()`). Используем `AppDescriptor`, `AppId`, `rt_apps` (`core/runtime`). DNS-безопасные слаги подчиняются единому формату `^[a-z][a-z0-9-]{1,63}$` (без `_`). Оптимистическая блокировка везде называется **`version`**, версия схемы — **`schema_version`**.

## 2. Канонические термины и запрещённые синонимы

| Понятие | Канонический термин | Устаревшие / избегаемые синонимы |
|---|---|---|
| Платформенное ядро | `FlexCMS` (`flexcms/*`, `FlexCMS\*`), слой `foundation` (`core/foundation`) | `axiomasoft/corex`, `CoreX\*` (после `P01`), `FlexChassis\*` (после `P11`), двусмысленный `core/core` |
| Топология развёртывания | `RuntimeTopology` (`classic`, `modular-box`, `distributed`) — глобально на инсталляцию | Per-app topology, `FlexCRM Box` вперемешку с `box` |
| Транспорт операций | `OperationBus` (`local` / `wire:<appSlug>`) + `BusInTransactionGuard` | `wire:<uuid>`, прямой `Http::post`, вызов внутри TX без `#[AllowInTransaction]` |
| Контекст исполнения | `ExecutionContext` (с обязательным `appId`) + `ScopeDimension($tenantId, $scopeType, $scopeId)` + `ScopePath` | `SiteScope`, жёсткий `site_id` в `core/*` |
| Иерархия настроек | `global → tenant → app → site` (CMS), `global → plan_app → account → company → department → active_role → user` (CRM), `x-flex-secret`, `x-flex-levels` | `system` вместо `global`, `is_encrypted`, `x-secret` |
| Идентичность | `core/identity`: `StaffUser` (`users`, `__Host-staff_sid`), `Customer` (`customers`, `__Host-customer_sid`), `sessions` | Дублирующий `users` в `site`/`tenancy`, `storefront_sid` |
| Расширение пользователя SaaS | `tnt_user_profiles` (`core/tenancy`) | Колонки SaaS в общей `users` |
| DAM-хранилище файлов | `core/dam` (`flexcms/dam`, `FlexCMS\Dam\`, таблицы `med_*`) | `core/media` (`corex/media`) |
| Веб-доставка медиа CMS | `packages/media` (`flexcms/media`, `FlexCMS\Media\`, `cms_med_*`) | `media-publication`, `mga_*` |
| Декларативный контракт модуля | `FlexCMS\Sdk\ModuleContract` (`homeApp()`, `serviceProviderClass()`) | Второй `ModuleManifest`, `appSlot()`, `cellId()` вне адаптера |
| Движок админки (слой 1) | `core/panels` (surface-agnostic, `renderers: {filament, vue}`, `NavTarget::page(...)`) | Закрытые `AdminNavGroup` / `SettingsCategory`, `getRouteName()` на регистрации |
| UI-кит админки (слой 2) | `core/admin-kit` (`FormSlotHandler`, `renderHook(HEAD_END)` + SRI, `bootstrap/cache/flex-admin-assets.php`) | `public/vendor/flex-admin/manifest.json`, `FilamentAsset::register()` для модульных JS |
| Портативный экспорт сайта | `packages/bundle` (`SiteBundle` v2, `bnd_jobs`, `bnd_cursors`) | Смешанный `packages/migrate`, `WordPressWxrImporter` |
| Подписанный локальный `dist` | `type: "artifact"` `platform-dist` (`build` → `sign`, `trust/keys.json`) | `type: "composer"` с `file:///dist/`, `../../` path-симлинки |
| Переименованные таблицы `corex_*` | `scp_*`, `srch_*`, `xfer_*`, `intl_*` | `corex_scope_*`, `corex_search_*`, `corex_transfer_*`, `corex_export_*`, `corex_rate_*`, `corex_reference_*` |

## 3. Единые коды ошибок RFC 9457 (`application/problem+json`)

| Код | HTTP | Назначение |
|---|---|---|
| `validation_failed` | `422` | Ошибка входного DTO / JSON Schema |
| `missing_idempotency_key` | `422` | Отсутствует обязательный `Idempotency-Key` (единый код для `local` и `wire`) |
| `idempotency_scope_mismatch` | `409` | Ключ идемпотентности привязан к другому actor/scope/operation |
| `idempotency_payload_mismatch` | `409` | Ключ идемпотентности привязан к другому JCS payload hash |
| `command_in_progress` | `409` | Неблокирующий `pg_try_advisory_xact_lock` не получен |
| `version_conflict` | `409` | Конфликт оптимистической блокировки (с указанием источника: `host` или `slot:<id>`) |
| `policy_epoch_drift` | `409` | Устарел epoch прав/доступа во время выполнения команды |
| `misdirected_host` | `421` | Неизвестный `Host` (запрещён fallback на основной сайт) |
| `forbidden` / `ai_action_forbidden` | `403` | Отказ `AzGuard`, попытка записи `envLocked` или блокировка опасного действия AI-агента |
| `asset_revoked` | `410` | Отозванный медиафайл (`med_tombstones` / `RestrictionJournal`) |
| `write_barrier_active` | `503` | Активен барьер записи при обновлении или восстановлении |
| `topology_route_unavailable` | `503` | В `OperationBus` не найден маршрут для целевого `appSlug` |
| `bus_in_transaction` | `500` | Вызов `OperationBus::dispatch()` внутри активной транзакции БД (в любой топологии без `#[AllowInTransaction]`) |
