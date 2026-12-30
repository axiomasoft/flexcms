# Реестр решений: подтверждённые (`D01`–`D16`), закрытые вопросы (`Q01`–`Q07`) и 1 микро-решение (`M01`)

Все ключевые архитектурные вопросы владельца **закрыты** и усилены по результатам 6 прицельных ревью **Claude Opus 5.5 (High)**.

## Часть A. Подтверждённые решения (`D01`–`D16`)

| ID | Решение | Обоснование / источник |
|---|---|---|
| `D01` | Упразднить `axiomasoft/corex` как отдельный репозиторий; `flexcms/*` — единое ядро экосистемы | Владелец + `corex@0ac54804` уже поглощён |
| `D02` | Перенести нейтральное шасси `flexcrm/packages/{kernel,wire,outbox,runtime,testing}` в `flexcms/core/*`; универсальные контракты SDK → `flexcms/sdk`, CRM-часть → `flexcrm/modules/crm/Sdk` | Устранение path-костылей + соблюдение `S17` |
| `D03` | Переименовать `core/media` → `core/dam` (`flexcms/dam`, `FlexCMS\Dam\`) | Устраняет коллизию с `packages/media` |
| `D04` | Вынести `users`, `customers`, `sessions` в `core/identity`; `core/tenancy` получает расширение `tnt_user_profiles` | Устраняет реальную DDL-коллизию `users` (Opus #1 C3/C4) |
| `D05` | 3 профиля развёртывания (`classic`, `modular-box`, `distributed`) с единым `OperationBus` и `BusInTransactionGuard` | Честная location transparency (Opus #2 C5) |
| `D06` | Двухуровневый AdminKit: `core/panels` (surface-agnostic реестры) + `core/admin-kit` (Filament 5 / Livewire 4 + `renderHook(HEAD_END)` ассеты с SRI) | Владелец + Opus #3 C12 |
| `D07` | Открытые `NavigationRegistry`, `SlotRegistry` (`FormSlotHandler` + `Atomic\|Outbox`), `SettingsSchemaRegistry`, `SearchProviderRegistry`, `AppPlacementRegistry` | Закрывает lifecycle сохранения слотов (Opus #3 C1/C4) |
| `D08` | Типизированный каскад настроек (`global → tenant → app → site` / 7 уровней CRM), `XChaCha20-Poly1305` `$enc`-конверт, `forGuest` после резолва, `octet_length` 64 КБ бюджет, `expectedVersion` | Устраняет все 5 багов `CascadeSettingsStore` (Opus #3 C7–C11) |
| `D09` | Единый переносимый **PG 17+** SQL в `WireCommandStore` (без ветвления `PgServerVersion`!) + флаг `strictBackendAffinity` в `TenantSqlTransaction` + усиленный `ClassicOutboxDriver` (lease, ordering, `sys_outbox_receipts`) | Убирает гонки и блокировку за PgBouncer (Opus #2 C1–C3, C7–C8) |
| `D10` | Разделить `flexcrm/packages/sdk` на Ring-1 `ModuleContract` (`homeApp()`, `serviceProviderClass()`) в `flexcms/sdk` и `CellModuleManifest` / CRM-контракты в `flexcrm/modules/crm/Sdk` | Убирает коллизию имён с Packman `ModuleManifest` (Opus #2) |
| `D11` | Вынести ровно **3** отдельных репозитория: **`flexstore`** (платный, + `commerz` + `1c-exchange`), **`flexcms-bitrix-migrate`** (бесплатный), **`flexcms-search-meilisearch`** (бесплатный). **WordPress-миграция удалена** (отдельного репо не будет) | Прямое решение владельца |
| `D12` | Оставить встроенными изолированными пакетами в `flexcms`: **`packages/chat`** (+ вендор **`chatom`** для комментов/чата/будущего форума), **`packages/seo`** (из коробки как в Bitrix, с привязкой к ревизиям), **`packages/forms`** и **`core/intl`** | Прямое решение владельца |
| `D13` | Оставить в `flexcms/extra/vendors/` **6 базовых вендоров** (5 Composer: `packman`, `azguard`, `tenant`, `vaulter`, `chatom` + 1 npm: `themeply`). Убрать только `commerz` → `flexstore` | Прямое решение владельца |
| `D14` | Единый локальный канал доставки `flexcms` — подписанный Ed25519 **`type: "artifact"`** `platform-dist` (`git archive`, stamped `version`, `trust/keys.json` + `platform-trust.json`, `build` → `sign`); `packages.json` только для `PubHub` | Устраняет 6 дефектов дистрибуции (Opus #4 C2–C6) |
| `D15` | Безопасный вынос без потери истории: `git tag pre-extraction-p09` → `git filter-repo` → квитанция `docs/extraction-receipts/*.json` → удаление в `flexcms` | Opus #4 C7 |
| `D16` | `FlexCRM Box` (`modular-box`) = 1 БД с полными схемами `cells.json`, `ENABLE + FORCE` InitPlan RLS, `BoxControlPlane` (без `modules/central/*`), самоподписанный `tenant_binding` (без `tenant-postgres`/`CREATEDB`), `profiles.json` + `gate --profile=box`, `pm.max_requests = 1` по умолчанию | Opus #5 C1–C10 |

## Часть B. Сводка закрытых вопросов `Q01`–`Q07`

| ID | Решение | Итог |
|---|---|---|
| `Q01` | PHP / PG | **Dual `PHP >=8.5 <8.7`** (`phpVersion: 80500` в PHPStan) + **PG 17 floor без ветвления `PgServerVersion`** (единый PG 17+ SQL в `WireCommandStore`, PG 19 в облачном `FlexCRM`/`Box` по `S07`) |
| `Q02` | `App` vs `Site` | **Раздельно:** добавлены `ExecutionContext::$appId`, `site_sites.app_id` и порядок `Host → App → Site` (Opus #1) |
| `Q03` | PHP namespace | **Полная унификация `FlexCMS\*`** + динамический AST-гард по `extra.flexcms.layer` и тест уникальности PSR-4 префиксов (Opus #1) |
| `Q04` | Admin UI `FlexCRM` | **Облако на Nuxt 4 SPA** поверх surface-agnostic `core/panels` (`renderers: {filament, vue}`); `Filament 5` `core/admin-kit` для `FlexCMS`/`Box` (опц. отдельная внутренняя консоль `central` с `__Host-central_sid`) |
| `Q05` | Границы выноса | **Закрыто владельцем:** выносим `flexstore`, `flexcms-bitrix-migrate`, `flexcms-search-meilisearch`; WordPress удаляем; `chat`+`chatom`, `seo`, `forms`, `intl` оставляем встроенными изолированными пакетами |
| `Q06` | `FlexCRM Box` | **Закрыто (Opus #5):** 1 БД (`acc_<hex>` схема, RLS всегда включён), `BoxControlPlane`, локальный Ed25519 `tenant_binding`, `pm.max_requests = 1` по умолчанию, `Octane` запрещён |
| `Q07` | Вендоры и `dist` | **Закрыто владельцем + Opus #4:** 6 базовых вендоров в `extra/vendors/` (`commerz` уходит в `flexstore`), единый `type: "artifact"` подписанный `platform-dist` |

## Часть C. Единственное микро-решение перед стартом `P01` (`M01`)

| ID | Вопрос | Вариант A (default в плане) | Вариант B |
|---|---|---|---|
| `M01` | **Каноническое Composer-имя 5 базовых PHP-вендоров (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`)** — критично убрать `rewrite.packages` в `sync-vendors.php`, чтобы исключить split-brain `packman/*` vs `axiomasoft/packman`! | **Оставить upstream `axiomasoft/*`** везде (и в `flexcms/extra/vendors/`, и во `flexcrm`, и в `platform-dist`) — **0 правок в upstream-репозиториях** | Переименовать пакеты прямо в **upstream-репозиториях** на короткие OSS-имена (`azguard/core`, `packman/core`, ...) и перевести `flexcrm` на них (выгодно, если `AzGuard` скоро выйдет в Open Source) |
