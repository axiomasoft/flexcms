# Карта классов 02: `core/kernel` и `core/testing`

> См. [ADR-004](../../adr/ADR-004-distributed-chassis-absorption-kernel-wire-outbox-runtime.md), [ADR-009](../../adr/ADR-009-php85-86-and-pg17-19-dual-compatibility-contract.md), [K05](../contracts/K05-kernel-wire-and-pg17-19-compat.md), [P02](../../phases/P02.md).

## 1. `core/kernel` (`flexcms/kernel`, `FlexCMS\Kernel\`, `php >=8.5 <8.7`)

| Старый путь (`flexcrm`) | Новый путь (`flexcms`) | Изменение |
|---|---|---|
| `packages/kernel/src/Database/TenantSqlTransaction.php` | `core/kernel/src/Database/TenantSqlTransaction.php` | Добавить флаг **`strictBackendAffinity`** (`false` в `classic`/PgBouncer transaction pooling, `true` в `distributed` direct/session) |
| `packages/kernel/src/Database/*` | `core/kernel/src/Database/*` | `RlsPolicyBuilder`, `FlexTenantMigration`, `MigrationDownGuard`, `SqlLexer` |
| `packages/kernel/src/{Json,Money,Identifiers,Hierarchy,Problem,StateMachine,Scope,Events,Ports,Entitlements,Sql}/*` | `core/kernel/src/*` | Namespace `FlexCMS\Kernel\*`; PHPStan `phpVersion: 80500` |

## 2. `core/testing` (`flexcms/testing`, `FlexCMS\Testing\`, dev)
- В **`P02`** переносятся 10 pure-testing классов (`GuardedPostgresProvisioner`, `TestRunJournal`, `PostgresCatalog`, `TestResourceGuard`, `ModuleTestCase`, `ProvisioningScenarioTestCase`, ...).
- **Отложены до `P05`** (импортируют `FlexChassis\Runtime`, который появляется в `P05`!): **`LaravelDestructiveGuard`**, **`PostgresAdmin`**, **`ServiceComponentTestCase`**.
- `phpunit/phpunit`: **`^11.5 || ^12.0 || ^13.0`** (работает и в `flexcrm` root, и в `flexcms`).
- `VerticalComplianceSuite` переносится в `flexcrm/modules/crm/Sdk`.
