# ADR-002: Единый словарь, анатомия пакета и RFC 9457

- **Статус:** Принято (v2)
- **Связанные контракты:** [K01](../specs/contracts/K01-monorepo-editions-and-arch-guards.md), [K05](../specs/contracts/K05-operations-idempotency-and-mcp.md)
- **Связанные документы:** [GLOSSARY.md](../GLOSSARY.md)
- **Связанные фазы:** [P01](../phases/P01.md), [P02](../phases/P02.md), [P03](../phases/P03.md)

## Контекст

В текущем коде и черновых спецификациях смешаны синонимы одних и тех же понятий (`Generation`/`Head`/`Candidate`/`SealRevision`, `Viewer`/`SitePrincipal`/`Actor`, `Node`/`Document`, `Grant`/`Placement`), встречаются несогласованные структуры папок пакетов и разнородные форматы ошибок (сырые строки исключений, ad-hoc JSON `{error: ...}`, разные коды статусов между PHP, HTTP и Livewire).

## Решение

1. **Канонический словарь ([GLOSSARY.md](../GLOSSARY.md)):**
   - Публикационная лестница состоит ровно из трёх терминов: **`Draft` → `Revision` → `Release`** (таблицы `cms_drafts`, `cms_revisions`, `pub_releases`, `pub_release_heads`).
   - Контекст исполнения: **`ExecutionContext`** (над `Tenant\Tenant`) с предметно-нейтральным **`ScopeDimension`** внутри `core/*`.
   - Идентичность и доступ: **`Principal`** (`PrincipalKind`: `Staff`, `Customer`, `Guest`, `ApiKey`, `Service`, `AiAgent`) и **`AccessDecision`** (`#[\NoDiscard]`).
   - Медиа: **`Asset`**, **`AssetVersion`**, **`Folder`**, **`Tag`**, **`Variant`**, **`Placement`**, **`Preset`**, **`Tombstone`**.
   - Кастомизация: каталог **`studio/`** (`shared/studio/` на VPS).

2. **Стандартная анатомия пакета (`core/*`, `packages/*`, `products/*`):**
   - `composer.json` — точные зависимости, `extra.laravel.dont-discover` поддерживается единой сборкой `editions/`.
   - `src/{Name}Module.php` — реализация `Packman\Modules\Contracts\Definition\ModuleDefinition` + фасетов `With*`.
   - `src/{Name}ServiceProvider.php` — только привязки в `register()` и лёгкие регистрации в `boot()`; **0 `loadMigrationsFrom()`**.
   - `src/Contracts/` — публичный API (`#[Api]`) и SPI (`#[Spi]`).
   - `src/Data/` — неизменяемые `final readonly class` DTO.
   - `src/Enums/` — backed PHP 8.5 enums.
   - `src/Errors/` — определения `ProblemDefinition` (RFC 9457) и коды ошибок.
   - `src/Internal/` — закрытая реализация (`#[Internal]`, защищается `InternalEncapsulationArchTest`).
   - `database/migrations/` — `PackmanMigration` (clean-slate PG 17, решение A2).
   - `tests/{Unit,Feature,Pg}/` — исключительно PHPUnit 12.

3. **Ошибки строго в формате RFC 9457 (`application/problem+json`):**
   - Все ошибки прикладного слоя (HTTP v1, MCP `core/tools`, Livewire/Filament) проецируются через `Packman\Errors\Contracts\ProblemRegistry` и `CoreX\Operations\Errors\Laravel\ProblemProjection`.
   - Обязательные поля: `type` (стабильный URI-код, например `urn:flexcms:problem:quote-changed`), `title`, `status`, `detail` (без утечки секретов, SQL и внутренних путей), `instance`, `code` (стабильный machine-readable snake_case), `correlation_id`, опционально `errors[]` (для `422`).
   - Запрещено классифицировать ошибки по тексту перевода или `Exception::getMessage()`.

4. **Правила PHP 8.5 и кодирования:**
   - `declare(strict_types=1);` в каждом файле, `final readonly class` для DTO и сервисов без мутируемого состояния.
   - `#[Override]`, `#[\NoDiscard]` на `AccessDecision` и квитанциях мутаций, `ext-sodium` для криптографии.
   - Время в БД строго `timestamptz(6)` в UTC; ID доменных записей — UUIDv7 (кроме коротких строковых ключей `node_id`/`handle` с `COLLATE "C"`).

## Последствия

- **Плюсы:** одинаковое чтение кода в `core/`, `packages/` и `products/`, нулевая двусмысленность в API и тестах, стабильная обработка ошибок на клиентах N−1 и в AI-агентах.
- **Цена:** обязательная проверка `InternalEncapsulationArchTest`, `PackageDependencyArchTest` и `ProblemDefinitionsTest` в CI.
