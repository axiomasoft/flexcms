# Runtime topologies

> **Decision ([ADR-013](../decisions/ADR-013-local-runtime-topologies.md)):** FlexCMS core supports only **`classic`** and **`modular-box`**. The `distributed` cell/Wire topology below is deprecated and scheduled for removal via `CA-25`…`CA-31`.

Choose one topology for the deployment with `FLEX_TOPOLOGY`. The application compiles it into `RuntimeOptions` before resolving the bus, event publisher or queue listeners. A service built with `AppBootstrap::create()` takes its topology from `AppBootstrapConfig`.

| Topology | Local operations | Publisher | Default FPM requests |
| --- | --- | --- | --- |
| `classic` | Application connection | Classic outbox | 500 |
| `modular-box` | Transaction, tenant marker, scoped GUCs and module role | Classic outbox | 1 |
| `distributed` | Compiled local routes or signed Wire | Partitioned PostgreSQL outbox | 1 |

Declare routes in `config/topology.php`. The target of a remote operation is `wire:<cell-slug>`. Compile the route table for the deployment before starting workers.

```sh
php artisan flex:topology:compile --json
```

A missing route cache grants no local routes in distributed mode. The repository's default route table maps every operation to `local`, so a cell host must replace it with its own operation inventory. A cache compiled for a different topology is rejected. Operations marked `#[AllowInTransaction]` can only be local.

## Modular box

The host admits an authenticated `ScopeContext` and binds it to the request or job. The account, scope and actor must agree with the operation and its execution context. The physical binding includes the current `public.tenant_binding` marker. Give the login access to read this marker and permission to assume each mounted module's `<table_prefix>_runtime` role. Both the login and module roles must be unprivileged and subject to RLS.

Provision `ENABLE ROW LEVEL SECURITY` and `FORCE ROW LEVEL SECURITY` with `RlsPolicyBuilder` during deployment. Its account, scope and visibility GUC names must match the admitted context. The box verifies the marker and sets transaction-local GUCs before switching role. Queries run in a repeatable read, read-only snapshot. Commands use read committed and may lock the authorization state until commit.

An authorized module role needs read access to the relevant AzGuard state and grants. PostgreSQL also requires update privilege on at least one column for `FOR SHARE`. Limit this to `UPDATE(panel)` on `azg_panel_state` and use an update policy with `WITH CHECK (false)` to prevent changes by module roles. Keep administrator write policies separate. See `AssembledModularBoxTest` for the tested grants, role reset, query plan and denied writes.

## Distributed cells

The host supplies an independent account database, a central registry and control-plane resources. The following environment settings use the existing database cache store for the central queue controls. Provide the central connection through the secret store as `DB_CENTRAL_URL` or set the individual `DB_CENTRAL_HOST`, `DB_CENTRAL_PORT`, `DB_CENTRAL_DATABASE`, `DB_CENTRAL_USERNAME` and `DB_CENTRAL_PASSWORD` settings.

```dotenv
FLEX_TOPOLOGY=distributed
DB_FAILED_QUEUE_CONNECTION=central
FLEX_TENANT_CENTRAL_CACHE_STORE=database
DB_CACHE_CONNECTION=central
DB_CACHE_LOCK_CONNECTION=central
FLEX_SCHEDULER_LOCK_STORE=database
```

Provision the failed-job and cache tables in the central database. Register a separate tenant cache store for account data. The queue checks both sync and database connections for `after_commit=false` and verifies that the configured control store is available independently of tenant connections.

For a SaaS host install `flexcms/tenancy`, enable `tenancy` in the [edition manifest](../architecture/CONFIGURATION-AND-COMPOSITION.md), set `FLEX_CONTEXT_PROFILE=saas` and `FLEX_TENANCY_CENTRAL_CONNECTION=central`. The host supplies `TenantRuntime`, `AccountIsolationMapper`, `TenantBindingAuthority` and the physical resources for the current account. A single-account process can use `CellTenantRuntimeFactory` with a pinned `CellTenantBinding`. Run the root migrations on the registry. Run the identity, foundation and tenant migrations on each account database. Provision the PostgreSQL `ltree` extension before creating the department hierarchy.

A cell service declares its ID, database schemas, runtime role and worker queues in `service.json`. `CellManifest` validates the file before connections open. A host may provide `CellDatabaseOptions` with explicit `PostgresEndpoint` values instead of defining the individual Laravel routes. Supply the direct migration endpoint only to a migration process. HTTP cells must bind `ContextRequestBoundary` before booting the HTTP kernel.

Register `CellRuntimeBindings` with the local cell ID, trusted peer origins and a secret mount. Declare `runtime.cells`, `runtime.control_plane_cell` and `runtime.role_to_cell_map` before registration. Keep signing keys under `wire/<cell>.json` and scoped worker grants under `wire/worker-<scope-id>.json`. A grant supplies the actor, active role and authorization epochs. The receiver verifies the signature, resolves the trusted database route and checks the current authorization fence before executing the command. Install its command ledger using `WireCommandStore::schemaSql()` and grant the cell login publication rights through `OutboxRoleMap` and `SchemaDdlBuilder`.

`AssembledDistributedTest` uses real PostgreSQL databases, the tenancy manager, physical marker verification, signed requests and responses, an epoch fence, idempotent replays and a partitioned outbox. Its in-process transport connects the sender to a test receiver. Verify DNS, TLS, peer reachability, connection pooling and the FPM process policy separately on the deployment.

```sh
scripts/run-qa.sh pg tests/Feature/Core/AssembledModularBoxTest.php tests/Feature/Core/AssembledDistributedTest.php
```
