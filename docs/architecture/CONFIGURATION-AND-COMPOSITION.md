# Configuration and application composition

## Adding an option

Use a package-owned readonly data class for installation-wide policy. A consumer depends on that class and reads its properties. Environment variables and their deployment names belong in `config/*.php`. String keys stop at the configuration boundary so a change to an internal property is visible to static analysis. A change to an external key needs a matching change to the section, config file, published schema and tests.

[Render](../../packages/render/src/RenderServiceProvider.php) is a small example. Register the defaults and sections together in the owning provider.

```php
$this->mergeConfigFrom(__DIR__.'/../config/flex-render.php', 'flex-render');
Configuration::register($this->app, new RenderConfigSection, new ThemeplyConfigSection);
```

[RenderConfigSection](../../packages/render/src/Config/RenderConfigSection.php) implements Packman's `ConfigSection`. Its `key()` identifies the subtree, `settingsClass()` identifies the result and `compile(ConfigReader $config)` builds a `RenderOptions`. Each nested section has its own output type. Call `$config->fail()` with the field name and a diagnostic that omits its value. Never put secrets in messages.

[Configuration](../../core/foundation/src/Config/Laravel/Configuration.php) supports three registration patterns.

| Registration | Use | Example |
| --- | --- | --- |
| `register` | One section, optionally with descendants | Render, DAM, runtime |
| `group` | A common root containing only sibling sections | Locale, currency, formatting and reference data under `flex-intl` |
| `bind` | A domain parser or a projection from an externally owned configuration map | Laravel application and session options |

The first resolution compiles a whole group. Packman reports unknown keys and validates declared types together. Doctor runs one validator per group, including groups that the current request never resolved. A custom parser owns the validation rules for its subtree. Projections of Laravel maps only validate the fields they consume. Two providers cannot bind the same options type.

Complete host overrides before registering providers. In assembled tests use `configureAssembledApplication()` during `LoadConfiguration`. Rebuilding the Laravel configuration cache and restarting long-lived processes picks up new installation options. Request, site, account and actor data belong in scoped services. Editable database settings retain their own hierarchy, versions and encryption keys.

Framework integrations still have to read or restore live values such as the active database connection or the current Laravel session cookie. Keep those operations in the relevant adapter. The middleware restores the previous cookie in a `finally` block.

## Choosing an edition

The application reads `edition.json` before Laravel provider registration. The development workspace enables two optional capabilities.

```json
{
    "edition": "cms",
    "enabledCapabilities": ["runtime", "chat"]
}
```

The [capability enum](../../app/Composition/Capability.php) describes which features an edition can enable. `optionalCapabilities` in a release manifest lists available choices. Only `enabledCapabilities` adds optional providers to the required ones. A missing list means no opt-ins. Unknown names, duplicates, incompatible combinations and missing selected providers fail at bootstrap. Install and lock the packages in a custom edition before enabling them. Changing a deployed manifest cannot add code to a signed archive.

The workspace installs optional packages for development. Each offline edition has its own closed dependency set. Runtime is required in `platform-core` and optional in CMS and Agency. The baseline editions exclude SaaS tenancy and Intl. The application adds these integrations when both sides participate.

- Publication and Search expose `App\Composition\Search\PublishedPageSearch::documents()` to index the active release. Document identity, site, locale and visibility come from the publication owner. A search consumer decides when to index the stream.
- Identity and Tenancy attach the admin panel to the verified account, physical database and restore epoch. A missing or mismatched binding blocks access.
- Intl registers the locale policy and its deferred currency and geography services. Supply `FLEX_INTL_CURSOR_SECRET` with at least 32 bytes. The removed reference fixture paths, `money.default_source` and locale settings keys are no longer accepted.

## Module and authorization contracts

Packman and Flex share `ModuleInventory` as their source of module definitions. Packman's `WithPanels` provisions a panel. Flex's `WithPanelContributions` contributes resources and settings to an existing panel. Register error definitions in the provider's registration phase. A host that assembles contributions later can enqueue them with `ProblemDefinitions::beforeFreeze()` before first registry resolution. Both the error and permission catalogs remain frozen during normal requests.

The admin panel admits two PostgreSQL transaction modes. A read-write command at READ COMMITTED checks permissions under a shared panel lock, so a concurrent revocation waits for completion. A read-only query at REPEATABLE READ evaluates permissions and data in the same primary snapshot. Revocations committed after that snapshot become visible in the next transaction. These checks bypass the shared decision cache.

For changes to permissions and application data in the same operation, use `AzGuard::withinAuthorityTransaction()` on the injected AzGuard instance. Start outside an existing transaction. Use the supplied writer connection for every write. The installer uses this contract for the owner grant, verification and step record. An exception rolls back all three.

## Declaring operations and placements

`flexcms/sdk` defines the PHP contracts shared by hosts. Keep product rules such as a workspace's hierarchy and retention policy in the product. `flexcms/foundation` compiles the declarations used by the platform into [OperationBinding](../../core/foundation/src/Invocation/Data/OperationBinding.php) and `AppPlacementDescriptor` objects. The compiled file stores only scalar values and arrays. Warm requests reuse the validated objects until the file is replaced.

Return handler class names from [WithOperations](../../core/foundation/src/Modules/Contracts/WithOperations.php). A handler with only `#[Operation]` reserves its ID for the owning module. To expose a v2 operation, write `handle()` with typed parameters and declare `#[ExposeRest]` and `#[RequiresPermission]`. The signature is the input schema. Implement `OperationHandler` with `#[OperationSchema]` only when a signature cannot express the input. See [GetPageOperation](../../packages/content/src/Operations/GetPageOperation.php) for a read with explicit input fields. Unsupported policies such as a Wire exposure or an entitlement without a platform adapter stop compilation.

- REST discovery defaults to `OperationAudience::Admin`. Use `#[OperationSchema(audience: OperationAudience::Public, capabilities: ['catalog.v2'])]` to publish an operation in the public OpenAPI document. Every invocation still checks permissions.
- `GET /api/v2/openapi.json` only describes public paths. The `authenticated` discovery mode also requires a verified caller for the index and document. The build-time contract snapshot includes both audiences.
- Clients see a shared capability only when all its owners are public and each allows the caller and client scopes. A module can still be inactive for the current tenant.
- MCP tools opt in with `#[ExposeMcp]` and `useOperationId: true`. The ID, policy and schema are shared by the registry, tools and contract snapshot.
- A placement with malformed restrictions fails compilation. An application without an access checker omits restricted placements.

## Deployment and upgrades

1. Set `flexcms.deployment` paths before boot. Stage 1 supplies `private_dir` for the topology, trust roots and barrier. An explicit `write_barrier_file` takes precedence. The panel reads `flexcms.brand`. The staff cookie uses `STAFF_SESSION_COOKIE` and must remain distinct from the public and customer cookies, including on local HTTP.
2. Use `flex-media.max_image_pixels` in pixels. Set `flex-media.scanner.driver` to a class implementing Vaulter's `ContentScanner`. Configure all three `processing.imgproxy` fields together, including `base_url`, `key_hex` and `salt_hex`.
3. Supply a non-empty `appId` when constructing `ExecutionContext`. Hosts enabling the kernel migration guard must declare `kernel.cell` and allow only trusted migration cells. The default allowlist is `central`.
4. Recompile both module manifests for a fresh release. The Flex registry schema is version 6. The compile commands can replace an obsolete manifest without first loading it. Generate caches within the target edition, then restart workers. The topology compiler requires the runtime package. See [runtime provisioning](../operations/TOPOLOGIES.md).
5. Preserve schema execution order from dedicated control storage through Central to Tenant. Use Packman's `ModuleStorage` contract to resolve the registry connection. The central connection owns `mod_central_records` and the tenant connection owns `mod_records`, even when they share one physical database.

**Existing installations need a data review before applying the new schema plan.** Inventory central module tables and journal entries previously created in Tenant. Back up both stores and rehearse a deployment-specific transfer or rebuild on a copy. Check ownership and row counts before activating the new release. No automatic cross-database data transfer runs during boot or installation.

Run the applicable checks in the target application through the pinned QA runner.

```sh
scripts/run-qa.sh exec php artisan modules:compile
scripts/run-qa.sh exec php artisan flex:modules:compile
scripts/run-qa.sh exec php artisan config:cache
scripts/run-qa.sh exec php artisan packman:config:validate
scripts/run-qa.sh exec php artisan route:cache
scripts/run-qa.sh exec php artisan flex:topology:compile --json
```
