# Спецификация единого Module SDK (MODULE-SDK-SPEC v2)

> Полная спецификация surfaces, оффлайн-компиляции, детекции конфликтов и блокировок жизненного цикла ([ADR-003](adr/ADR-003-unified-module-sdk-and-packman-consolidation.md), [K02](specs/contracts/K02-module-sdk-compilation-and-locks.md)).

## 1. Реальная опора на `extra/vendors/packman` (read-only)

1. **`extra/vendors/packman/packages/plugins` НЕ удаляется** — он является жёсткой зависимостью `azguard/*`, `vaulter/*`, `chatom/*` и `commerz/*`.
2. **Все собственные модули (`core/*`, `packages/*`, `products/*`, `studio/*`) объявляются через `Packman\Modules\Contracts\Definition\ModuleDefinition`:**
   - Возвращает `Packman\Modules\Data\Lifecycle\ModuleManifest` (`make($composerName)`, `title`, `description`, `tablePrefix`, `requires`, `suggests`, `editions`, `components`, `settings`, `panelProviders`, `featureFlags`, `listens`, `onEnable/onDisable/onPurge/onUpgrade`).
3. **11 существующих фасетов `Packman\Extensions\Contracts\*` (используются 1-в-1):**
   - Composition: `WithCapabilities`, `WithPanels`, `WithSlots`.
   - Configuration: `WithConfiguration`, `WithDatabaseSettings`.
   - Persistence: `WithDatabaseRegistration`, `WithSchema`.
   - Runtime: `WithDiagnostics`, `WithFeatureFlags`, `WithLifecycleHooks`, `WithUpgradeHook`.
4. **8 платформенных фасетов `CoreX\Modules\Contracts\*` (в `core/core`, до реализации [UR-01](specs/upstream-requests/UR-01-packman.md)):**
   - `WithPermissions` → поставляет права в `AzGuard\Sources\Source` (`ModuleManifestPermissionSource`).
   - `WithRoutes` → декларативные HTTP-маршруты (проверяются `ConflictDetector` через `Uri\Rfc3986\Uri`).
   - `WithOperations` → регистрация `CoreX\Operations\Definition\Data\Operation` и `#[McpExposure]`.
   - `WithEvents` → контракты `Outbox` и слушатели.
   - `WithCompileTimeDiscovery` → статические списки классов без filesystem scan в runtime.
   - `WithBlocks` → определения блоков для `FlexCMS\Render\CompileBlocks`.
   - `WithBlueprints` → code-first `BlueprintDefinition` для `FlexCMS\Content\Blueprints`.
   - `WithPublicationPolicies` → проверки готовности и политики отключения для `FlexCMS\Publication`.
5. **Мост к вендорным плагинам (`CoreX\Modules\PackmanPluginBridge`):** адаптирует `OutboxConsumer::KIND`, `Commerz` и `Chatom` слоты/возможности из `packman/plugins` к единому реестру модулей без правок в `extra/vendors/`.

## 2. Оффлайн-компиляция `php artisan flex:modules:compile`

- Регистрируется через `$this->optimizes()` в `CoreX\Modules\ModulesServiceProvider`.
- **Жёсткие требования:**
  1. Выполняется **без подключения к БД** (Docker/CI build stage).
  2. Пишет атомарно (временный файл + `fsync` + `rename`) в `bootstrap/cache/flex-modules.php`.
  3. **0 `Closure`** — только скаляры, массивы и `class-string` (совместимость с `config:cache` и `'serializable_classes' => false`).
  4. Порядок обнаружения (`DiscoverySource`): `core` → `official` → `studio` → `marketplace`.
- **Конвейер проверки (`fail-fast`):**
  1. `DependencyGraphSolver`: SemVer проверка + топологическая сортировка Кана (запрет циклов и отсутствующих обязательных зависимостей).
  2. `ConflictDetector`: коллизии `tablePrefix`, имён таблиц, ключей блоков, URL-путей (`Uri\Rfc3986\Uri`), `Single`-слотов, дублирующихся `operationId`.
  3. Генерация плоских таблиц маршрутизации, фасетов, прав, блоков и `extender`-привязок (`whenModule()`).

## 3. Жизненный цикл, блокировки PG 17 и карантин

| Сценарий | Блокировка PG 17 | Поведение при сбое |
|---|---|---|
| Однотранзакционный `enable`/`disable`/DDL | `pg_try_advisory_xact_lock(classid, objid)` (безопасно за PgBouncer) | Полный откат транзакции DDL; не-core модуль помечается `degraded` |
| Внетранзакционные операции (`CONCURRENTLY`, длинные бэкфиллы) | Таблица `sys_lifecycle_locks` (lease + heartbeat + `owner_token`) | Истечение lease → безопасный перехват или `flex:modules:repair` |
| `SchemaSet` миграции | `CoreX\Schema\SchemaGroupExecutor` (строго группами: `Dedicated('control')` → `Central` → `Tenant`) | Сбой на одном `SchemaScope` блокирует переход к следующему |
| Смена активного состояния | Инкремент `state_epoch` в `mod_modules` / `sys_settings` | `EnsureModuleActive` и Octane-воркеры сбрасывают локальный снимок |

## 4. `ModuleActivationGate` (fail-closed)

- `Packman\Modules\Contracts\Lifecycle\ModuleActivationGate` **не принимает `User`** — он проверяет только `(ContextScopeInterface $ctx, string $module, string $edition)`.
- Если не зарегистрирована ни одна политика допуска → отказ `activation_gate_unconfigured`.
- Если хотя бы одна политика возвращает `deny` → отказ (единое правило `any-deny-wins`).
- Авторизация действий администратора (нажать кнопку «Установить») — отдельная проверка `AzGuard`.

## 5. `core/schema` — PG 17 движок схем

Универсальные классы, перенесённые из `packages/delivery/src/Schema/` поверх `packman/schema`:
- `PgCatalogIntrospector`, `CatalogSnapshotDiffer`, `CatalogDeltaValidator` (4-сторонняя эквивалентность каталога).
- `SqlTokenLexer`, `MigrationStaticAnalyzer` (запрет `DROP COLUMN`, `RENAME COLUMN`, неконкурентной тяжёлой перестройки без `lock_timeout`).
- `MigrationInspector`, `DisposableDatabaseGuard`, `SchemaLockGuard`, `SchemaGroupExecutor`, `CompareSchema`, `PlanSchema`, `ApplySchema`.
- Полная карта переноса: [01-sdk-and-schema-engine.md](specs/classes/01-sdk-and-schema-engine.md).
