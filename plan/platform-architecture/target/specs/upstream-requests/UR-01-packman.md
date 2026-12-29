# UR-01: `packman` — фасеты компиляции и движок схем PG 17

- **Upstream-репозиторий:** `/home/vostrikov/projects/packages/packman` (текущий пин: `0.1.4` @ `22c62dbb`)
- **Статус:** Неблокирующая (host-fallback в `core/core` и `core/schema`)
- **Связанные фазы:** [P02](../../phases/P02.md)

## Что ALREADY есть (не запрашивать!)
- 11 фасетов `Packman\Extensions\Contracts\*` (`WithCapabilities`, `WithPanels`, `WithSlots`, `WithConfiguration`, `WithDatabaseSettings`, `WithDatabaseRegistration`, `WithSchema`, `WithDiagnostics`, `WithFeatureFlags`, `WithLifecycleHooks`, `WithUpgradeHook`).
- `Packman\Modules\Contracts\Definition\ModuleDefinition`, `ModuleManifest`, `ModuleActivationGate`, `ModuleLifecycle`, `mod_*`.
- `Packman\Plugins\*` — **сохраняется без изменений** (жёсткая зависимость 4 других вендоров).
- `Packman\Schema\{SchemaPlanner, SchemaMigrationGuard, SpaceSchema, ParitoneSqlMigrationSource}`.
- `Packman\Filament\PackmanFilamentPlugin` + хуки `RefusesSurfaceBoot`/`RefusesEditableColumns`/`FilamentGate`.

## Точечный запрос в upstream

1. Добавить в `packman/core/src/Extensions/Contracts/` платформенные фасеты: `WithPermissions`, `WithRoutes`, `WithOperations`, `WithEvents`, `WithCompileTimeDiscovery`, `WithBlocks`, `WithBlueprints`, `WithPublicationPolicies`.
2. Добавить в `packman/modules` оффлайн-компилятор `CompiledRegistryStore` (0 `Closure`, атомарный `rename`), `DependencyGraphSolver` (SemVer + Kahn DAG) и `LifecycleLockStrategy` (`pg_try_advisory_xact_lock`).
3. После стабилизации `core/schema` в `flexcms` перенести 12 универсальных PG 17 классов (`PgCatalogIntrospector`, `CatalogSnapshotDiffer`, `CatalogDeltaValidator`, `SqlTokenLexer`, `MigrationStaticAnalyzer`, `MigrationInspector`, `DisposableDatabaseGuard`, `SchemaLockGuard`, `SchemaGroupExecutor`, `CompareSchema`, `PlanSchema`, `ApplySchema`) в `packman/schema`.
4. Опционально: добавить PHPStan-правила в `packman/devtools` (запрет `class_exists()` для модулей, мутируемых `static`, паритет `#[Internal]`/`@internal`).

## Fallback в монорепо до выхода upstream-релиза
Все новые фасеты живут в `core/core/src/Modules/Contracts/`, компилятор — в `core/core/src/Modules/`, PG-движок — в `core/schema`. При принятии `UR-01` адаптер переключается на `Packman\*` без изменения модулей `packages/*`.

## Критерий закрытия
- Тесты `packman`: `ModuleLifecycleTest`, `SchemaSetsPgTest`, новые `OfflineCompileTest` и `MigrationStaticAnalyzerTest` зелёные.
- `packman/plugins` сохраняет 100% обратную совместимость для `azguard`, `vaulter`, `chatom`, `commerz`.
