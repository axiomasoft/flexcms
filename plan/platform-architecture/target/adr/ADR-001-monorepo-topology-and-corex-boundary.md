# ADR-001: Единый монорепозиторий и граница `CoreX`

- **Статус:** Принято (v2)
- **Связанные контракты:** [K01](../specs/contracts/K01-monorepo-editions-and-arch-guards.md)
- **Связанные фазы:** [P01](../phases/P01.md), [P02](../phases/P02.md), [P12](../phases/P12.md)
- **Связанные заявки upstream:** [UR-01](../specs/upstream-requests/UR-01-packman.md)

## Контекст

Текущий проект разделён на два репозитория (`corex` и `flexcms`) с двойным вендорингом `flexcms/extra/corex/extra/vendors/`, а в локальной копии `extra/corex/packages/` присутствуют только 12 из 23 пакетов upstream `corex` — отсутствуют `operations` (205 ф.), `tools` (29 ф., MCP `2025-11-25`), `workflow`, `scheduler`, `search-meilisearch`, `search-custom-fields` и `search-intl`. В то же время 7 экосистемных библиотек (`packman`, `azguard`, `vaulter`, `tenant`, `commerz`, `chatom`, `themeon`) являются самостоятельными upstream-репозиториями.

Нужно устранить двойной вендоринг, забрать недостающие web-agnostic пакеты `CoreX`, сохранить строгую извлекаемость `CoreX\*` и обеспечить строгий read-only режим `extra/vendors/` (решение A1).

## Решение

1. **Единый монорепозиторий платформы с тремя логическими уровнями + плоский `extra/vendors/`:**
   - **Vendors (`extra/vendors/`, строго read-only):** ровно 7 upstream-экосистем, закреплённых SHA-256-дайджестами в `extra/manifest.json` и проверяемых `VendorReadOnlyArchTest` (`scripts/sync-vendors.php` / `composer vendor:verify`):
     - `packman` (`0.1.4`: `core`, `modules`, `plugins`, `panels`, `schema`, `filament`, `devtools`, `testkit`) — `packman/plugins` **сохраняется** (жёсткая зависимость `azguard/*`, `vaulter/*`, `chatom/*`, `commerz/*`).
     - `azguard` (`2.0.0`: `core`, `scopes`, `audit`, `filament`).
     - `vaulter` (`1.0.0`: `core`, `media`).
     - `tenant` (`1.0.0`: `core`, `laravel`, `postgres`, `panels`).
     - `commerz` (`dea33caa`: `core`, `catalog`, `pricing`, `inventory`, `shipping`, `sales`, `promotions`, `b2b`, `subscriptions`, `stored-value`, `testkit`).
     - `chatom` (`1.0.0`: `core`, `attachments`, `forum`, `poll`, `voice-message`, `webhooks`, `testkit`).
     - `themeon` (каталог `extra/vendors/themeply`, пакет `@themeply/css`).
   - **Tier 1 — `core/` (ровно 17 web-agnostic пакетов `CoreX\*`):**
     `core`, `schema`, `access`, `operations`, `media`, `custom-fields`, `intl`, `search` (поглощает `search-custom-fields` и `search-intl`), `search-meilisearch`, `notifications`, `webhooks`, `import-export`, `scheduler`, `workflow`, `tenancy`, `panels`, `tools`.
   - **CRM-only исключения:** 4 пакета upstream `corex` (`tasks`, `tasks-workflow`, `recurrence`, `recurring-tasks`) НЕ переносятся в монорепо и остаются в архиве upstream `corex` / FlexCRM. Пакет `corex/chat` (7 ф.) переносится в `products/chat/` в фазе [P10](../phases/P10.md).
   - **Stage-1 Bootstrapper:** `bootstrapper/` (`FlexCMS\Bootstrapper\`, 0 зависимостей от Laravel/`CoreX`/`vendor/`).
   - **Tier 2 — `packages/` (ровно 12 пакетов `FlexCMS\*`):**
     `site`, `trust`, `setup`, `system`, `media`, `content`, `publication`, `render`, `blocks`, `forms`, `extensions`, `migrate`.
   - **Tier 3 — `products/`, `editions/`, `config/platform/`, `studio/`, `examples/`:**
     - `products/store/core` (`FlexStore\Core\`, 0 зависимостей от `FlexCMS\*`), `products/store/cms-bridge` (`FlexStore\CmsBridge\`), 4 аддона `products/store/{promotions,b2b,subscriptions,stored-value}`.
     - `products/chat` (`FlexChat\`).
     - `editions/{cms,store,store-enterprise,agency}`, `config/platform/`, `studio/` (`shared/studio/` на VPS), dev-only `examples/{studio-pickup-demo,store-demo}`.

2. **Однонаправленный граф зависимостей (контролируется AST-тестами `tests/Arch/*`):**
   - `extra/vendors/*` → запрещены импорты `CoreX\*`, `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `App\*`.
   - `core/*` → разрешены `extra/vendors/*`, запрещены `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `App\*`.
   - `packages/*` → разрешены `extra/vendors/*`, `core/*` (в строгом DAG), запрещены `FlexStore\*`, `FlexChat\*`, `Commerz\*`, `Chatom\*`, `App\*`.
   - `products/store/core` → запрещены `FlexCMS\*`, `FlexChat\*`, `App\*`.
   - `bootstrapper/` и `packages/trust/src/Verify/` → только чистый PHP 8.5 + `ext-sodium` (`ARCH-12`).

3. **Единый стек тестирования и контроля качества (решение A3):**
   - Root `composer.json` использует **PHPUnit 12** (`phpunit/phpunit: ^12.0`, `"pestphp/pest-plugin": false`), **PHPStan Level 8** (`phpstan-strict-rules` + `packman/devtools/config/phpstan-base.neon`), **`composer-dependency-analyser`**, **Pint**, **Rector** и AST-тесты `tests/Arch/*` на `nikic/php-parser`.
   - Все тесты поглощённых пакетов `core/*` переводятся на PHPUnit 12 в [P01](../phases/P01.md) — никаких смешанных раннеров в монорепо.

## Последствия

- **Плюсы:** нулевой двойной вендоринг, единый `composer.lock`, полные 17 пакетов `CoreX`, строгая read-only гарантия вендоров, единый тестовый стек PHPUnit 12, сохранение возможности извлечения `core/` через `git subtree split`.
- **Цена:** разовая миграция тестов поглощаемых пакетов `core/*` на PHPUnit 12 в [P01](../phases/P01.md) и строгая дисциплина `specs/upstream-requests/` для любых изменений вендоров.
