# Классы 01: Module SDK и движок схем (`core/core`, `core/schema`)

> Связанные спецификации: [MODULE-SDK-SPEC.md](../../MODULE-SDK-SPEC.md), [K02](../contracts/K02-module-sdk-compilation-and-locks.md), [UR-01](../upstream-requests/UR-01-packman.md). Фаза: [P02](../../phases/P02.md).

## 1. Реальные контракты `extra/vendors/packman` (read-only)

| FQCN | Сигнатуры | Использование в v2 |
|---|---|---|
| `Packman\Modules\Contracts\Definition\ModuleDefinition` | `abstract public function manifest(): ModuleManifest` | Базовый класс всех модулей `core/*`, `packages/*`, `products/*` |
| `Packman\Modules\Contracts\Lifecycle\ModuleActivationGate` | `check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision` | Fail-closed допуск (не принимает `User`!) |
| `Packman\Extensions\Contracts\Composition\{WithCapabilities,WithPanels,WithSlots}` | `definedCapabilities()`, `providedCapabilities()`, `panelProviders()`, `definedSlots()`, `slotContributions()` | Используются напрямую |
| `Packman\Extensions\Contracts\Configuration\{WithConfiguration,WithDatabaseSettings}` | `configRoot()`, `settingsNamespace()`, `defaultSettings()`, `sensitiveSettings()` | Используются напрямую |
| `Packman\Extensions\Contracts\Persistence\{WithDatabaseRegistration,WithSchema}` | `tablePrefix()`, `tableNouns()`, `migrationPath()`, `schemaSetProviders()` | Используются напрямую |
| `Packman\Extensions\Contracts\Runtime\{WithDiagnostics,WithFeatureFlags,WithLifecycleHooks,WithUpgradeHook}` | `healthChecks()`, `featureFlags()`, `onEnableHook()`, `onUpgradeHook()` | Используются напрямую |
| `Packman\Schema\Contracts\Migration\SchemaMigrator` | `migrate()`, `migrateSets(array $ids, ?string $connection): array`, `status()` | Вызывается ТОЛЬКО через `SchemaGroupExecutor` (один `SchemaScope` на вызов!) |
| `Packman\Plugins\*` | `ExtensionPlugin`, `PluginManifest`, `Capabilities`, `Contributions` | **Не удаляется** — обслуживает `azguard`, `vaulter`, `chatom`, `commerz` |

## 2. Новые платформенные классы `core/core` (`CoreX\Modules\`)

| Класс | Основные сигнатуры | DI / Риски |
|---|---|---|
| `Contracts\{WithPermissions,WithRoutes,WithOperations,WithEvents,WithCompileTimeDiscovery,WithBlocks,WithBlueprints,WithPublicationPolicies}` | Декларативные методы, возвращающие только скаляры, DTO и `class-string` | Никаких `Closure` в возвращаемых значениях! |
| `Discovery\ModuleDiscoverer` | `discover(array $sources): list<ModuleDescriptor>` | Порядок `core → official → studio → marketplace` |
| `Compiler\DependencyGraphSolver` | `solve(array $descriptors): list<ModuleDescriptor>` | SemVer + Kahn DAG; fail-fast на циклах |
| `Compiler\ConflictDetector` | `assertClean(array $descriptors): void` | Проверка `tablePrefix`, ключей блоков, URL (`Uri\Rfc3986\Uri`), `Single`-слотов, `operationId` |
| `Compiler\CompiledRegistryStore` | `write(CompiledModules $compiled): void`, `load(): CompiledModules` | Атомарный `tmp + fsync + rename` в `bootstrap/cache/flex-modules.php`; 0 `Closure` |
| `Console\CompileModulesCommand` | `flex:modules:compile` (в `$this->optimizes()`) | Работает **без подключения к БД** |
| `Lifecycle\LifecycleLockStrategy` | `withXactLock(string $key, Closure $fn): mixed`, `acquireLease(string $key, int $ttl): LockToken` | `pg_try_advisory_xact_lock` для транзакционного DDL; `sys_lifecycle_locks` для внетранзакционного |
| `Bridge\PackmanPluginBridge` | `syncContributions(CompiledModules $compiled): void` | Мост к слотам `packman/plugins` без правок в `extra/vendors/` |
| `Middleware\EnsureModuleActive` | `handle(Request $request, Closure $next, string $module): Response` | Проверка по `state_epoch` (Octane-безопасно) |

## 3. Таблица переноса `packages/delivery/src/Schema/` (30 файлов → `core/schema`)

| Старый путь (`packages/delivery/src/Schema/`) | Целевой путь (`core/schema/src/`) | Действие |
|---|---|---|
| `PgCatalogIntrospector.php`, `CatalogSnapshotDiffer.php`, `CatalogDeltaValidator.php` | `Introspection\*` | Перенос |
| `SqlTokenLexer.php`, `MigrationStaticAnalyzer.php`, `MigrationInspector.php`, `PlanIndexValidator.php` | `Analysis\*` | Перенос + запрет `DROP COLUMN`/`RENAME COLUMN` |
| `ApplySchema.php`, `CompareSchema.php`, `PlanSchema.php`, `SchemaGroupExecutor.php`, `SchemaLockGuard.php`, `DisposableDatabaseGuard.php` | `Execution\*` | Перенос; `SchemaGroupExecutor` разделяет `Dedicated → Central → Tenant` |
| `SchemaCatalogSnapshot.php`, `SchemaComposition.php`, `SchemaDiff.php`, `SchemaExecutionHooks.php`, `SchemaPlan.php`, `SchemaPolicy.php`, `SchemaReport.php` | `Data\*` | Перенос |
| `Exceptions/{SchemaDriftException,SchemaException,SchemaLockTimeoutException,SchemaPlanException,SchemaSplitConnectionException,UnsafeDatabaseResetException}.php` | `Exceptions\*` | Перенос |
| `Contracts/VendorMigrationResolver.php` | `Contracts\VendorMigrationResolver.php` | Перенос (используется `CommerzMigrationResolver` и `ChatomMigrationResolver`) |
| `DeliverySchemaServiceProvider.php`, `DeliverySchemaSets.php`, `Console/SchemaCommand.php` | `packages/setup/` + `packages/system/` | Разделение: платформенные команды `flex:schema` уходят в `packages/setup` |

*(На время `P02`–`P03` в `packages/delivery/src/Schema/` сохраняются тонкие `@deprecated` прокси-реэкспорты, чтобы `app/Bridge/Boot`, `storefront`, `content` и `studio-pickup` компилировались до удаления `packages/delivery/` в [P04](../../phases/P04.md).)*
