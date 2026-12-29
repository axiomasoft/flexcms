# ADR-003: Единый compile-time Module SDK поверх `Packman` и `core/schema`

- **Статус:** Принято (v2)
- **Связанные контракты:** [K02](../specs/contracts/K02-module-sdk-compilation-and-locks.md)
- **Связанные спецификации:** [MODULE-SDK-SPEC.md](../MODULE-SDK-SPEC.md), [01-sdk-and-schema-engine.md](../specs/classes/01-sdk-and-schema-engine.md)
- **Связанные заявки upstream:** [UR-01](../specs/upstream-requests/UR-01-packman.md)
- **Связанные фазы:** [P02](../phases/P02.md)

## Контекст

В экосистеме `extra/vendors/packman/` существуют два дополняющих механизма:
- `packman/modules` (`ModuleDefinition`, `ModuleManifest`, `ModuleActivationGate`, `ModuleLifecycle`, таблицы `mod_modules`, `mod_records`, `mod_lifecycle_log`);
- `packman/plugins` (`ExtensionPlugin`, `PluginManifest`, `PluginRegistrar`, `Capabilities`, `Contributions`, `Extensions`).

Аудит показал, что **`azguard/*`, `vaulter/*`, `chatom/*` и `commerz/*` жёстко требуют `packman/plugins` (`^0.1.1`/`^0.1.2`)**. Следовательно, удалять `packman/plugins` в монорепо нельзя (решение A1). Кроме того, в `packages/delivery/src/Schema/` накопились ~24 универсальных PG 17 класса планирования, интроспекции и статического анализа миграций, которые дублируются с `tools/schema/`.

## Решение

1. **Сохранить `extra/vendors/packman/packages/plugins` как read-only вендорную библиотеку.** Все вендоры продолжают работать через её существующие контракты без локальных правок.
2. **Единый прикладной Module SDK для `core/*`, `packages/*`, `products/*` строится поверх `Packman\Modules\Contracts\Definition\ModuleDefinition` + 11 реальных фасетов `Packman\Extensions\Contracts\*`:**
   - Composition: `WithCapabilities`, `WithPanels`, `WithSlots`.
   - Configuration: `WithConfiguration`, `WithDatabaseSettings`.
   - Persistence: `WithDatabaseRegistration`, `WithSchema`.
   - Runtime: `WithDiagnostics`, `WithFeatureFlags`, `WithLifecycleHooks`, `WithUpgradeHook`.
3. **Платформенные фасеты в `core/core` (`CoreX\Modules\Contracts\*`)** (до принятия upstream-заявки [UR-01](../specs/upstream-requests/UR-01-packman.md)):
   - `WithPermissions`, `WithRoutes`, `WithOperations`, `WithEvents`, `WithCompileTimeDiscovery`, `WithBlocks`, `WithBlueprints`, `WithPublicationPolicies`.
   - Адаптер `CoreX\Modules\PackmanPluginBridge` связывает `ModuleDefinition` с существующими слотами/возможностями `packman/plugins` там, где они используются вендорами (`OutboxConsumer::KIND`, `Commerz`, `Chatom`).
4. **Оффлайн-компиляция `php artisan flex:modules:compile`:**
   - Работает **без подключения к БД** (Docker/CI build stage).
   - Генерирует атомарный `bootstrap/cache/flex-modules.php` (только скаляры, массивы и `class-string`; **0 `Closure`**, совместимо с `config:cache` и `'serializable_classes' => false`).
   - Включает `DependencyGraphSolver` (SemVer + Kahn DAG) и `ConflictDetector` (fail-fast на циклах, дублировании `tablePrefix`, коллизиях URL `Uri\Rfc3986\Uri`, ключей блоков и `Single`-слотов).
   - Подключается в `$this->optimizes()` Laravel 13.
5. **Блокировки lifecycle и `state_epoch` на PG 17:**
   - Однотранзакционный DDL и enable/disable защищаются `pg_try_advisory_xact_lock(classid, objid)` (безопасно за PgBouncer transaction pooling).
   - Операции вне транзакции (индексы/длительные задачи) используют таблицу `sys_lifecycle_locks` в `core/core`.
   - Изменение активного набора модулей инкрементирует `state_epoch` для безопасного сброса кэшей Octane-воркеров.
6. **Универсальное PG-ядро схем выделяется в `core/schema` (`CoreX\Schema\`):**
   - Переносит универсальные классы из `packages/delivery/src/Schema/` (`PgCatalogIntrospector`, `CatalogSnapshotDiffer`, `CatalogDeltaValidator`, `SqlTokenLexer`, `MigrationStaticAnalyzer`, `MigrationInspector`, `DisposableDatabaseGuard`, `SchemaLockGuard`, `SchemaGroupExecutor`, `CompareSchema`, `PlanSchema`, `ApplySchema`).
   - **`SchemaGroupExecutor`** строго группирует наборы по `SchemaScope` (`Dedicated('control')` → `Central` → `Tenant`), потому что реальный `DefaultSchemaMigrator::migrateSets()` в `packman/schema` запрещает смешивать разные `SchemaScope` в одном вызове.
   - `MigrationStaticAnalyzer` проверяет expand-only правила (запрет `DROP COLUMN`, `RENAME COLUMN`, неконкурентных тяжелых перестроек без `lock_timeout`).
   - В [UR-01](../specs/upstream-requests/UR-01-packman.md) зафиксирован запрос на перенос `CoreX\Schema` в `packman/schema` после стабилизации.

## Последствия

- **Плюсы:** нулевая поломка вендоров (`packman/plugins` нетронут), 100% оффлайн-компиляция модулей, безопасный `SchemaGroupExecutor` поверх реального `packman/schema`, PG 17 блокировки, совместимые с PgBouncer.
- **Цена:** два уровня фасетов (`Packman\Extensions\Contracts\*` + `CoreX\Modules\Contracts\*`) до принятия `UR-01`, явно задокументированные в [MODULE-SDK-SPEC.md](../MODULE-SDK-SPEC.md).
