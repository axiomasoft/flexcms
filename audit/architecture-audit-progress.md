# Architecture Audit Progress

Resume here. Status: `pending | in_progress | audited`. Verdict: `sound | improved | backlog-logged`.
Specs for everything not implemented live in [architecture-backlog.md](architecture-backlog.md).

**Next node:** none — all 41 backlog items done (ready for final DoD verification).

## Coverage

| Domain | Package | Status | Inspected entrypoints / symbols | Verdict | Commits |
|---|---|---|---|---|---|
| 1 | core/panels | audited | `NavigationRegistry`, `SlotRegistry`, `PanelContributionRegistry`, `NavTarget`, `ScopesToActiveScope`, `FlexGlobalSearchProvider`, `SettingsFormRegistry`, `AppPlacementRegistry` | improved | 3ca971b3 |
| 1 | core/admin-kit | audited | `FormSlotCoordinator`, `AdminKitServiceProvider`, `AdminAssetRegistry`, `JsonSchemaSettingsForm`, `FlexPage`/`FlexResource`, `Make*Command` | improved | 3ca971b3 |
| 1 | core/sdk | audited | `OperationContext`, `Attributes/*`, `Settings/*`, `Entity/*`, `Access/*` | backlog-logged | 3ca971b3 |
| 1 | core/extensions | audited | `ApplyPackage`, `ClaimRequest`, `RequestInstall`, `DisablePackage`, `PackageStore`, `ReadGrant`, `Access`, `HandlerPolicy`, `EnsureHandler`, `RunRequests` | improved, backlog-logged | 3ca971b3, 09b34064 |
| 2 | core/access | audited | `PanelAccessChecker`, `CoreXAccessContextMapper`, `ModuleManifestPermissionSource`, `ScopedFieldPolicy`, `Principal`, `AuthOptions` | improved | 09b34064 |
| 2 | core/identity | audited | `StaffUser`, `Customer`, `AdminAzGuardPanelProvider`, `StaffPanelRequestGuard`, `IdentityServiceProvider` | improved | 09b34064, a875acd1 |
| 2 | core/tenancy | audited | `TenantRuntimeManager`, `ResolveTenantFromHost`, `HostAccountResolver`, `AccountStatusGate`, `IdTokenVerifier`, `JwksKeySet` | sound, backlog-logged | a875acd1 |
| 2 | core/trust | audited | `EnvelopeVerifier`, `ReceiptVerifier`, `ReleaseVerifier`, `TrustRoots`, root rotation, sequence guard | sound, backlog-logged | a875acd1 |
| 3 | core/custom-fields | audited | `JsonbFieldValues`, `ShadowBackfill`, `FieldBindingsRegistrar` | sound, backlog-logged | dfaaac82 |
| 3 | core/workflow | audited | `StartIntentWorker`, `ApprovalBatchRepository` | improved, backlog-logged | dfaaac82 |
| 3 | core/intl | audited | `LocaleContext`, `IntlServiceProvider` | backlog-logged | dfaaac82 |
| 3 | core/import-export | audited | `SqlImportExportFactory`, `SqlTransferExecutor`, `DatabaseExportRunner` | sound | dfaaac82 |
| 3 | core/notifications | audited | `SqlNotificationCenter`, `DeliveryCoordinator`, `DeliveryStore` | sound, backlog-logged | dfaaac82 |
| 4 | packages/blocks | audited | `BlocksModule`, `blocks/*/Definition.php` | sound | 7f9a708a |
| 4 | packages/bundle | audited | `SiteBundleExporter`, `SiteBundleImporter`, `BundleJobRepository`, `BundleServiceProvider` | improved, backlog-logged | 7f9a708a |
| 4 | packages/chat | audited | `ChatManager`, `ChatServiceProvider`, `ChatSpaceResource` | sound, backlog-logged | 7f9a708a |
| 4 | packages/seo | audited | `SeoServiceProvider`, `UpdateSeoMetaOperation`, `SeoMetaRepository` | improved, backlog-logged | 7f9a708a |
| 4 | packages/content | audited | `ContentRoutes`, `CreatePage`, `SaveDraft`, `ContentAuthorizer`, `PageMetadataInput` | improved, backlog-logged | 9bed4fb3, 7f9a708a |
| 4 | packages/publication | audited | `PublishRelease`, `ResolvePage`, `ReadPublishedPage`, `ReleaseRows`, `ReleaseStore`, `PersistentReleaseStore`, `PublicationServiceProvider` | improved, backlog-logged | 9bed4fb3, 7f9a708a |
| 4 | packages/render | audited | `CompileBlocks`, `RegistryCacheWriter`, `BlockRegistry`, `RenderPage`, `RenderServiceProvider` | improved, backlog-logged | 7f9a708a |
| 4 | packages/site | audited | `TrustHostsMiddleware`, `ResolveSite`, `SiteRoutes`, `SiteDirectory`, `SiteServiceProvider` | improved | 9bed4fb3, 92ab0ecc |
| 4 | studio | audited | empty directory; loaded by `BlockSources` | sound | 7f9a708a |
| 5 | bootstrapper/src | audited | `StageOne`, `HttpTransport`, `ReleaseLock`, `Preflight` | sound, backlog-logged | 7f9a708a |
| 5 | core/setup | audited | `Host`, `InstallIntent`, `PlanInstall`, `RunInstall`, `RunStep`, `VerifiedInstall`, `SetupSchemaCommand` | backlog-logged | 7f9a708a |
| 5 | app | audited | `AdminPanelProvider`, `SiteOverviewWidget` | backlog-logged | 7f9a708a |
| 5 | config | audited | `database`, `octane`, `runtime`, `topology`, `settings`, `platform/schema-map.json` | improved, backlog-logged | 92ab0ecc, 7f9a708a |
| – | core/{dam,foundation,kernel,operations,outbox,runtime,scheduler,schema,search,system,testing,tools,webhooks,wire}, packages/{forms,media} | baseline | hardened before this audit; opened only where another node leads there | – | 3b6205f2 |

## Cross-cutting patterns

- **Declared but not enforced.** Contribution DTOs carried `permission`, `panels`, `requiredFeature`, or nav items that no consumer read. When auditing a declarative contract, grep for a reader of every property.
- **Fail-open inference.** Scoping guessed columns from `$fillable` and skipped the constraint when context was missing. Scoping is now declared and closed by default.
- **Two ambient context channels.** `ExecutionContextRunner`/`ContextStateHolder` versus the container-bound `ExecutionContext`. See backlog A-01.
- **Per-request registry feeding worker-lifetime registries.** `PanelContributionRegistry` is flushed by Octane, its targets are not, so every feed must be idempotent by key.

- **Test doubles hide wiring.** Every suite stubbed `AccessChecker`, so nobody saw that the real one denied everything. Each core port needs one test on the assembled app.
- **Nullable constructor defaults.** The container passes `null` for an unbound `?Foo $foo = null` even when `Foo` is instantiable. Make a needed dependency non-null.
- **Interfaces nobody implements.** `SiteDirectory`, `BlockRegistry` and `ProfileRuntimeContext` were consumed but never bound. Resolve every controller, command dependency and service in the assembled app after wiring changes: a sweep of 215 classes found three such faults in one run.

## Audit log

### Domain 1

**core/panels, core/admin-kit** (3ca971b3)
- Fixed: contributed `navItems` never reached Filament; slot `permission`, module feature and `panels` were ignored; slots were appended again on every Octane request; scoping failed open; resource nav targets passed parameters into Filament's `name` argument.
- Sound: `AdminAssetRegistry` (path safety, atomic publish, SRI), `WorkerStateRegistry`, `UsePanelSessionCookie` under Octane, `JsonSchemaSettingsForm` secret handling, `NavigationRegistry` topological sort, `SearchProviderRegistry`, `AppPlacementRegistry`.

**core/sdk**
- Sound: validating readonly value objects, zero I/O, `OperationContext` boundary validation, `#[Operation]` invariants (a mutation must declare idempotency).
- Logged: about 28 public symbols have no consumer in `core/`, `packages/` or `app/`, and there are three parallel settings-level models (A-02).

**core/extensions**
- Fixed: `ExtensionResource` listed packages of every installation.
- Fixed: `Access` accepted staff through its own identity mapping and used `core/identity` without declaring it.
- Logged: the worker cannot complete any request (R-07); environment reads in `PackageStore` (R-08).
- Sound: lease CAS and fencing in `ClaimRequest`, digest and signature verification, DDL rejection, atomic store writes in `PackageStore`.

### Domain 2

**core/access, core/identity** (09b34064)
- Fixed: in the assembled app the real `AccessChecker` denied every operation, for five independent reasons:
  1. it required an entry in the Packman entity registry, which compiles to zero entities;
  2. permissions declared by modules never reached the AzGuard catalog, and content, publication and media declared none;
  3. `StaffUser` was not a `Principal`;
  4. staff grants are stored under `staff_user` but were looked up under `staff` or `user`;
  5. without tenant isolation, grants are stored under the global tenant but were looked up under the installation id.
- Fixed: deactivated staff are denied at the access decision, on every channel (`RevocablePrincipal`).
- Guarded by `tests/Feature/Access/AssembledAuthorizationTest.php` (real catalog, real grants, PostgreSQL).
- Sound: guests denied first, API key abilities intersected with grants, AI agents require a delegating user, staff and customer guards and cookies kept apart, `AuthOptions` validation, scoped container lifetimes under Octane.

**Request context: packages/site, core/foundation** (9bed4fb3)
- Fixed: no route entered a site context, so public routes answered 404 or 403 and staff routes never saw signed-in staff (wrong guard and cookie).
- Fixed: two ambient contexts could disagree. `ContextStateHolder` is now the only one that is written.
- Fixed: the request tenant was the installation id, while the installer, media, chat and events use the site's account id.
- Fixed: a queued job without a context inherited the previous job's site.
- Fixed: approval batches were readable and decidable by any staff member; now they need the batch's site and `cms.publication.publish`. Private media needs the site of the request.
- Guarded by `tests/Feature/Site/SiteRequestContextTest.php` (assembled route table, PostgreSQL).
- Logged: `/admin` itself still answers 500 (R-12); content endpoints cannot resolve the block registry (R-13).

**Grants inside a transaction: core/identity** (a875acd1)
- Fixed: AzGuard denies every check while its own connection has an open transaction, and staff operations re-check permission inside theirs, so `CreatePage`, `SaveDraft`, `PublishRelease` and similar writes were always denied. Grants now use a second connection to the same database (`AuthorityConnection`). It opens only when a check needs it; plan for up to one extra PostgreSQL connection per staff worker.
- Consequence: a grant written inside an operation's transaction is a separate commit, and a check does not see uncommitted staff changes.

**Media delivery and schema settings: packages/site, config** (92ab0ecc)
- Fixed: `SiteDirectory` had no implementation, so every `/media/*` and `/files/*` URL answered 500.
- Fixed: `corex-operations.schema` is mandatory and was set nowhere, so `flex:schema` and every operations or webhook store failed to construct. `config/corex-operations.php` now declares it.
- `flex:schema` stopped at the missing host profile; fixed with A-04, see Domain 5.

**core/tenancy**
- Not in `bootstrap/providers.php` and used by no other package: an optional SaaS package.
- Sound: host taken only from the validated request, generation-fenced host cache, session and guard dropped on entry and exit, fail-closed account status, one-time state/nonce/PKCE, algorithm allow-list, JWKS refetch cooldown.
- Logged: token expiry not required and poisoned JWKS cache (R-15).

**core/trust**
- Sound: strict envelope fields, format/role/issuer binding, domain-separated Ed25519, receipts bound to installation, product, profile and domain, monotonic sequence guard, dual-signature root rotation.
- Logged: root validity window is stored but not enforced (A-03).

### Domain 3

**core/workflow** (dfaaac82)
- Fixed: an expired approval batch could still be approved, because nothing calls `expirePending()`. The decision itself now requires `expires_at` in the future, and the endpoint answers 410.
- Sound: `StartIntentWorker` claims by compare-and-swap, keeps an effect ledger, checks digests and handles unknown outcomes.
- Logged: an approval has no effect, and its token is stored in plain text (R-16).

**core/custom-fields**
- Sound: field-level authorization on read and write, a hidden record is reported as unavailable, optimistic document revisions, idempotent write receipts, one SQL snapshot per batch, bounded and resumable backfill with verification before the switch.

**core/import-export**
- Sound: bounded batches, fenced checkpoints, target lookup before each write, source drift refused. `SqlImportExportFactory` passes the runtime guard on both paths; only the reference store is optional.

**core/notifications**
- Sound: idempotent `notify` by request digest, delivery outcomes without proof are never resent, visibility checked again at send time, bounded inbox scans.

**core/intl**
- Logged: `LocaleContext` is always `en` and nothing uses it (R-17).

**Composition**
- Custom fields, workflow, intl, import-export, notifications, scheduler, search and webhooks are not registered in `bootstrap/providers.php`; their providers boot cleanly when added. Consumers treat them as optional and skip work silently (A-05).

### Domain 4

**packages/render, content, publication** (7f9a708a)
- Fixed: production had no way to compile blocks and nothing bound `BlockRegistry`; only tests called `CompileBlocks`. `flex:blocks:compile {release}` now builds an immutable release from module blocks, themes and studio overrides and activates it; the provider binds the active release. A failed build keeps the previous one.
- Fixed: `PageMetadataInput` could not be constructed. The route owner now supplies the slug rules, and an invalid slug answers 422.
- Guarded by `tests/Feature/Render/BlockReleaseCommandTest.php`: compile, bind, create a page through the real route with a stored grant, read the public site.
- Not covered: publishing a page and rendering it in the assembled app.
- Sound: compiled release is checksummed and published atomically, head advanced by compare-and-swap with receipts, events and audit in one transaction, public cache only for strictly static pages, manifest memo keyed by restore epoch.
- Logged: shipped `agency` theme cannot be compiled (R-13); integrity hashing on every request (R-18); permission checks that skip when no checker or principal is given (R-19).

**packages/seo, packages/bundle** (7f9a708a)
- Fixed: neither provider was registered, so their panels, settings and commands did not exist.
- Logged: bundle import is not atomic and archives are held in memory (R-20).

**packages/blocks, packages/chat**
- Sound: blocks are plain declarative definitions; the chat gateway checks the space on every call and the resource passes the acting principal.

### Domain 5

**bootstrapper/src**
- Sound: no framework imports, TLS verification on, redirects off, response size limit, minimal child environment, strict hand-off result.
- Logged: possible pipe deadlock in `StageOne` (R-21).

**core/setup, app, config**
- Sound: private file and lock checks, runtime role without DDL rights, step journal with input and result digests.
- Fixed (A-04, dc968761): nothing provided the host profile, so no database could be installed or migrated. The release build now records it, and hosts verify it by digest.
- Fixed on the way: Packman loaded its migrations on its own beside the pinned schema; the grant tables were created on a second connection, which the executor rejects; an index rebuilt inside one migration counted as a duplicate; the default site step wrote a column that does not exist.
- Incompatible schema changes now need a reviewed entry in `config/platform/approved-compatibility.json`, bound to the hash of the migration.
- Fixed (R-27, f47ce323): module sets declared as central could not be installed. The audit log table was one of them, so every permission grant failed on an installed release.
- Logged: the release pipeline does not build the profile yet (R-28); the full installer is unproven (R-29); stale caches shared between releases (R-22); duplicate topology and app id settings (R-23).

### Cross-package review (2026-12-31)

- Method: dependency graph from source references, reachability from the registered providers, and a probe that boots the app and resolves every `Flex\` binding.
- Package boundaries hold: no package imports another package's `Internal` namespace. The only real cycle is `runtime` and `testing`: `AppBootstrap` and `CellBootstrap` use the destructive-command guard from `core/testing`. Move the guard to `runtime`.
- Main finding: duplicated concepts, not weak classes. Context, operations, events, module state and publishing each have more than one implementation. Targets are T-01 to T-06 in the backlog.
- Not measured: test quality inside packages, and the behaviour of `modular-box` and `distributed`, which no test assembles.

### T-01 & A-05: Typed compositions and binding/reachability gates (a54f88e0)

- Classified all 38 packages with `extra.flexcms.kind` (`library` for 5, `module` for 33) and declared `core/operations`'s provider.
- Created `app/Composition/{Edition,Composition,Compositions}.php` and replaced `bootstrap/providers.php` with `Compositions::providersForBootstrap()`. Registered `scheduler`, `notifications`, and `workflow` in `cms` and `agency` (plus `editions/{cms,agency}/{composer.json,edition.json}`).
- Fixed domain errors for missing `BlockRegistry` (`BlockReleaseUnavailableException`) and unbound `PipelineHooks` (`DomainException('operation_pipeline_hooks_unbound')`); guarded `ScheduledReleasePlanner` in `boot()`; switched `AccessIntegrationRegistrar::boot()` to `configurePanels()` so panel-less `platform-core` boots cleanly; switched `SchedulerSchemaSets`/`WorkflowSchemaSets` to `SchemaLifecycle::Platform` for `sys_*` tables; pruned dropped indexes in `RecordSchema`.
- Removed 2 dead `\Internal\` files (`MessageReceiptIdentity`, `MetricAttributes`). Added `flexcms.optional_features` reporting (`--json` supported) to `flex:doctor`.
- Added Gate 1 (`tests/Feature/Core/EditionCompositionBindingsTest.php`) and Gate 2 (`tests/Arch/CompositionReachabilityArchTest.php`).
- Logged R-30 (P2) to remove all remaining legacy `corex` naming with zero compatibility shims.

### R-29 & R-10: Full Stage-1 installer and AzGuard owner role (ef9722dd)

- Implemented `OwnerRole` (`#[Role('owner')]`, `#[SuperAdmin]`) and `AdminOwnerGrant::grantSiteOwner()` on the AzGuard `admin` panel; wired `Step::Role` in `RunInstall` to grant `owner` idempotently and verify `AccessChecker::allowed($staff, 'cms.document', 'write')`. Guarded by `AssembledAuthorizationTest` (9/9).
- Wired `public/index.php` (closed pool + `/_environment`), `artisan` (`flexcms:install-stage1`), `ClosedInstallController` (`403 /install`), `SetupTenantContextResolver`, `SetupPhysicalBindingVerifier`, `RenderedPageResponse` `X-Release` header, `SiteDirectoryPort::ensureDefaultSite(..., $accountId)`, `Fpm::binary()/isAvailable()`, and `ProbeInstall` real FPM probing (deferring `/admin/login` until R-12).
- Removed `mod_modules` read from `RunInstall` and from `TableOwnershipArchTest::READ_ONLY_ALLOWLIST`; fixed built-edition packaging (`identity` in `BuildEditions`, `App\` PSR-4 in edition `composer.json`, multi-dir `LocalAutoload`, local `ModuleDiscoverer`/`SetupSchemaCommand` roots), stale `SiteSchemaSets` runtime prerequisite, `IndependentControlStore` -> `ControlStoreIsolation`, `Host` scope/topology/write-barrier config, `RunStep` `'running'` stage, `StaffWorkPrincipal` for durable work, `SiteContext::siteIdOf(ExecutionContext)`, `ReadPage` public policy, `PublishHome` `canonicalDomain`, and `ProbeInstall` `r<N>` generation label.
- Verified end-to-end by `tests/Feature/Setup/FullInstallerTest.php` (`editions/cms` archive -> `StageOne::start()` -> two empty PG17 DBs + non-DDL `site_runtime` -> real `php-fpm` -> `ready: true`, 35 assertions), reproducible builds (`cms` & `agency`), `vendor-verify`, full `qa`, and full `pg` (208/208, 5,943 assertions).

### R-12: Packman admin panel, admission gate, and site-scoped AzGuard grants (c452242e)

- Registered `AdminPackmanPanelProvider` (id `'admin'`, `StaffUser`, guard `'staff'`) via `PanelExtensionBridge::registerProviders()` and `StaffPanelAdmissionGate` (`mayAct()` + `flexcms.installation_id` check). Added `axiomasoft/packman-panels` to `core/identity/composer.json`.
- Wired exact AzGuard visibility for `ScopesPlugin::required(Site)` + `requireMembership(SiteMembership::class)`: added `ExecutionContextScopeResolver` to `AdminAzGuardPanelProvider`, implemented `MapsAssignmentScope` + `ProvidesAssignmentScope` (`ContextAware` + `site()`) on `Document`, and implemented `FiltersAccessQueries` on `SiteMembership`.
- Added `AuthorizesPage` + `$azguardKey` to `DeveloperCluster`, `SettingsCluster`, and `PublicationCluster`; registered `BladeHeroiconsServiceProvider` in `Compositions::uiProviders()` and added `blade-ui-kit/blade-heroicons` alongside `blade-ui-kit/blade-icons` in `composer-dependency-analyser.php`; declared the 12 resource `->abilities([...])` on `AzGuardPlugin::make()` while keeping `enforce(true)` on both plugins; removed unused `->databaseNotifications()` from `AdminPanelProvider` (FlexCMS uses `core/notifications`).
- Updated `ProbeInstall` to verify Filament 5 `/admin/login` (200 with login form), `/admin` (302), and `foreign.invalid/admin/login` (404/421) over real `php-fpm`.
- Verified by `SiteRequestContextTest` (8/8, including deactivated staff 403 and site-scoped `/admin/pages` 200), `FullInstallerTest`, `AdminPanelPluginArchitectureTest`, `AzGuardPluginEnabledTest`, `route:cache`/`route:clear`, `vendor-verify`, full `qa` (402 unit, 66 arch, 14 integration, 3 octane), and full `pg` (210/210, 5,974 assertions).

### R-13: Shipped themes, compiled blocks in edition builds, and 503 without active release (f003ae2d)

- Moved the demo `studio.pickup-points` override and theme `defaults` entries out of shipped `themes/{agency,showcase}` into `examples/studio-pickup-demo/themes/{agency,showcase}`, leaving only token palettes in shipped themes; updated `bench/src/{CompileBlocksBench,RenderPageBench,ValidateDocumentBench}.php` and `tests/Feature/Content/ContentTestCase.php`.
- Pinned vendored `@themeply/css` defaults in `packages/render/config/flex-render.php`, allowed `'agency'` profile in `CompileBlocks`, made `BlockSources` deterministic and `BlockReleases` store relocatable sorted relative root paths in `active.php`.
- Registered `flex:blocks:compile` via `RuntimeConfigGate::allowBuildCommand()` and wired `modules:compile` (with `APP_ENV=testing`) + `flex:blocks:compile` into `tools/release/build-editions.php` for both `cms` and `agency`; updated `FullInstallerTest` to verify the pre-compiled release directly from `application.zip`.
- Added `BlockReleaseUnavailableException::render()` returning `503 release_unavailable` (problem+json for API/content/MCP, HTML for public pages) and required `BlockRegistry` in `PublicationServiceProvider`'s `ReadPage::class` binding so `/api/v1/page` fails closed with `503 release_unavailable` when no release is active.
- Verified by `BlockReleaseCommandTest` (5/5, 89 assertions), `FullInstallerTest`, reproducible builds (`editions/cms` and `editions/agency` bit-for-bit identical via `compare-editions.php`), `phpbench` (16/16), `route:cache`/`route:clear`, `vendor-verify`, full `qa` (402 unit, 66 arch, 14 integration, 3 octane), and full `pg` (212/212, 6,023 assertions).

### R-07: Extension worker runs under requester staff principal with required EnsureHandler (28c8615c)

- Made `EnsureHandler` required in `ApplyPackage` (bound explicitly in `ExtensionsServiceProvider`) and refused claims without non-empty `subject_id`.
- Updated `RunRequests` (`flex:extensions:run`) to resolve `--installation`/`--epoch` with fallback to `ConfiguredInstallation` (failing with `missing_installation_or_epoch` when missing/invalid), build `ExecutionContext` from the claim, resolve requesting `StaffUser` (scoped to `installation_id`, implementing `RevocablePrincipal` so deactivation revocation is enforced), and execute inside `ExecutionContextRunner::run(..., new Purpose('extensions:apply'))` + `WorkAuthentication::run()`.
- Bound `SetupPhysicalBindingVerifier` as `PhysicalBindingVerifier` in `SetupServiceProvider` so `GuardedModuleLifecycle` and `DeploymentHealth` verify topology in non-tenancy editions.
- Updated isolated Capsule tests (`ExtensionTestCase`, `ExtensionDataNoDdlTest`, `ExtensionEnableNoAutoPublishTest`, `ExtensionLeaseCasTest`) to pass `EnsureHandler`, refreshed edition dist pins, and added `tests/Feature/Extensions/AssembledExtensionWorkerTest.php` (7/7, 127 assertions, zero container doubles on real PG17 app + control clusters).
- Verified by reproducible builds (`editions/cms` 18,090 files & `editions/agency` 18,115 files bit-for-bit identical via `compare-editions.php`), `route:cache`/`route:clear`, `vendor-verify`, full `qa` (402 unit, 66 arch, 14 integration, 3 octane), and full `pg` (219/219, 6,151 assertions).

### A-01: Host front-controller boot, restore-epoch sync, and stale queued context rejection (c50eb458)

- Added `Host::discoverPrivateDir()`, `Host::fromPrivateDir()`, `Host::readRestoreEpoch()`, and `Host::syncRestoreEpoch()` persisting `$private/restore-epoch` (`0600`) alongside `FLEXCMS_RESTORE_EPOCH` and `flexcms.restore_epoch`.
- Updated `public/index.php` (keeping `/_environment` strictly gated on `FLEXCMS_CLOSED_POOL`) and `artisan` to boot through `Host::fromPrivateDir()` when an installed private directory is present.
- Updated `RunInstall` to sync `$plan->binding->restoreEpoch` after `Step::Marker` and use it for the provisioning `ExecutionContext`; updated `RotateRestoreEpoch::apply()` to sync `restore-epoch` file/env after commit.
- Updated `ContextRegistrar`'s `Context::hydrated()` listener to validate queued payloads via `ExecutionContextRunner::hydrate($payload, $currentEpoch)`, throwing `StaleEpochJobException` and clearing the holder on epoch mismatch.
- Added env cleanup in `AssembledAppTestCase`, `RecoveryTestHarness`, and `FullInstallerTest`, refreshed edition locks/pins, and verified with `SiteRequestContextTest` (9/9), `FullInstallerTest` (clean subprocess HTTP + `artisan` + `RotateRestoreEpoch` + stale hydrate probes), `PitrDisasterRecoveryTest`, `StaleEpochAndWalGapTest`, `OctaneContextLeakTest`, reproducible builds (`cms` & `agency`), `route:cache`/`route:clear`, `vendor-verify`, full `qa` (402 unit, 66 arch, 14 integration, 3 octane), and full `pg` (220/220, 6,182 assertions).

### T-02: One ambient context and typed ExecutionContext/Principal contracts (dfa18ae6, f21215ec, f1a1aede)

- **Part 1 (`dfa18ae6`, PR #14):** Added `ExecutionContextTenantResolver` reading `ContextStateHolder` (tenant -> `AccountRef`, site/workspace -> `WorkspaceRef`, fail-closed with `CentralContextException` when unbound except explicit `runUnscopedConsole()`, implementing `Resettable` registered in `WorkerStateRegistry`). Deleted `SingleAccountResolver` and `SetupTenantContextResolver`. Updated `NullTenancyManager::runFor()` to switch/restore `ContextStateHolder`, preserved `outerContext` across `WorkQueueBoundary` frames, added `SiteWorkScopeDirectory` in `packages/site`, fixed `ntf_notifications.scope_id` NOT NULL in `SqlNotificationCenter::notify()`, and scoped `SweepRunner::runnable()` by `workspace_scope_key`. Guarded by `tests/Feature/Core/AmbientContextIsolationTest.php` (4/4 on real PG17).
- **Part 2a (`f21215ec`, PR #15):** Typed `ContextStateHolder::principal()`/`setPrincipal()` as `?Principal`. Deleted `ExtensionScope`, `FormScope`, and `Render\SiteContext`. Replaced untyped `object $scope`/`$site`/`$actor`/`$viewer` with `ExecutionContext` and `?Principal` across `core/extensions`, `packages/forms` (removing the `ReflectionClass` hack in `PublishedForm`), `packages/render`, `packages/site`, `packages/content/src/Preview/IssuePreview.php`, `PublicBlockPresenter`, `DisableExtensionCoordinator`, and `RenderPageBench`.
- **Part 2b (`f1a1aede`, PR #16):** Deleted `packages/publication/src/Internal/ScopeContext.php` and `packages/publication/src/Internal/ContentBridge.php`. Typed `core/runtime/src/Operations/` with `Flex\Kernel\Scope\ScopeContext` and typed ALL remaining `packages/publication/src/` contracts, adapters, queries, services, commands, and `PublicationPage` with `ExecutionContext` and `Principal`/`?Principal` (using `GuestPrincipal::instance()` for anonymous reads and `$viewer instanceof Principal` in `PublicationPage` and `PublicPageController`). Added zero-allowlist `tests/Arch/TypedExecutionContextArchTest.php` forbidding untyped `object/?object` context/viewer parameters and verifying all 6 deleted scope/bridge classes do not exist.
- Verified end-to-end: `vendor-verify`, full `qa` (Pint 2900, Rector, PHPStan L8 2582, `deps` 1622, Blade QA 45, unit 402/402, arch 69/69, octane 14/14, bootstrapper 3/3, `ci-pins`), `test:octane` (14/14), `pg` (224/224, 6,273 assertions including built `cms` and `agency` editions), and `phpbench` (16/16).

### T-04 & R-24: Multi-consumer outbox delivery, `flex:events:work`, `flex:doctor`, and form delivery via outbox (442348cf)

- Added multi-consumer fan-out `ClassicOutboxDispatcher::dispatch()` (per-consumer receipts recorded immediately upon each consumer's success; acks event only when all subscribed consumers have receipts or when 0 subscribe; retries skip already-receipted consumers; removed dead `@phpstan-ignore` via `assertOutsideTransaction()` helper).
- Added `OutboxEventConsumer`, `OutboxHealthReader`, `EventConsumerDescriptor`, `EventConsumerRegistry` (compiled `flex-modules.php` with offline `ModuleDiscoverer` fallback), `OutboxEventProcessor` (executes each consumer inside the event's reconstructed `ExecutionContext`), `SqlOutboxHealthReader`, `DistributedBrokerPublisherConsumer`, and `WorkEventsCommand` (`flex:events:work`).
- Removed legacy `RelayOutbox` (`corex:messaging:relay`), scheduled `flex:events:work --once` every minute (`withoutOverlapping()`), added `flex:events:work` to `SystemServiceProvider` write barrier, and surfaced `failedOutboxEvents` / `outbox_failed_events` in `flex:doctor`.
- Wired `WarmPublishedPageConsumer` and `IndexPublishedPagesConsumer` (with `PageCache`-backed lookup in `PublishedPageSearchService`) in `PublicationModule` (`WithEvents`), and routed form notifications/webhooks through `DeliverFormSubmissionConsumer` in `FormsModule` (R-24: single transactional `forms.submission.received` v1 outbox insert, zero synchronous post-commit sends, graceful when `NotificationCenter` is absent, SSRF checks preserved, real `WorkAuthentication` + `WorkScopeRunner` frame via `StaffPrincipalLookup`).
- Fixed `FormsServiceProvider` to resolve `WorkAuthentication` via `class_exists()` rather than `$app->bound()`, and verified fresh-checkout discovery without `bootstrap/cache/flex-modules.php`, `config:cache`, `route:cache`, `schedule:list`, `vendor-verify`, full `qa` (Pint 2907, Rector, PHPStan L8 2589, deps 1615, Blade 41/41, unit 402/402, arch 69/69, octane 14/14, ci-pins), `pg` (239/239 including `AssembledOutboxDeliveryTest` and `FullInstallerTest`), and `phpbench`.

### T-05: One module registry and one module state (54af5caa)

- Created `FlexPackmanModuleDiscovery` feeding Packman's `ModuleRegistry` from Flex's `ModuleDiscoverer` (filtering `WithPanels` to Packman `PanelProvider` implementations and removing the unused D9-violating `site.site` Entity extender from `SiteModule`), yielding 21 Packman manifests and 20 Flex modules.
- Made `ModuleStateStore` read-only via `PackmanModuleStateStore` + `ModuleCompositionPolicy` (`DiscoverySource::Core`/`Official` and `'flexcms/foundation'` always active); deleted `DatabaseModuleStateStore`, `InMemoryModuleStateStore`, `TransactionalModuleManager`, and `RepairModuleCommand`; removed dead `'degraded'` branch from `EnsureModuleActive`; enforced module state in `OperationsBindingsRegistrar` and `OutboxEventProcessor`.
- Fixed 4 real lifecycle/build bugs surfaced by assembled PG17 tests: added `BoxedLifecycleInventory` + `LifecycleCatalogue::expectedOwners()` provider filtering, added `BoxedSavedViewInventory`, fixed `sys_settings` column `'key'` -> `'setting_key'` in `CoreModuleReferences`, and purged host-copied `bootstrap/cache/{modules,flex-modules,config,packages,services,routes-*}.php` in `tools/release/build-editions.php` before `modules:compile`.
- Verified by `AssembledModuleStateTest`, rewritten `OctaneModuleStateEpochTest` and `TransactionalDdlRollbackTest`, `AssembledOutboxDeliveryTest`, `OctaneWorkerIsolationTest`, `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2909, Rector, PHPStan L8 2591, deps 1616, Blade 41/41, unit 402/402, arch 69/69, octane 14/14, ci-pins), `pg` (241/241 including `FullInstallerTest` for `cms` and `agency`), and `phpbench`.

### R-28: Build the release profile in the release pipeline (30588470)

- Updated `BuildEditions` (`tools/release/build-editions.php`) to run `flex:release:profile` against two fresh temporary PG17 databases per edition (dropped in `finally` with `WITH (FORCE)`), ship `bootstrap/{plan,registry,schema-map}.json` inside `application.zip` and exported alongside release outputs, and remove manual `plan.json` assembly.
- Added `pg-app`/`pg-control` services to CI `reproducible-release` job and `$(COMPOSE) up -d --wait` to `Makefile` `release-check`.
- Deleted `config/platform/schema-map.json`, `core/setup/src/ReleaseFiles.php`, and 20 dead Wave 1/2 release scripts/helpers (`-21,536` lines total); cleaned `composer-dependency-analyser.php` (kept `symfony/yaml` for offline `editions/agency/composer.lock` generation); refreshed offline dist locks via `lock-editions.php`.
- Verified by `FullInstallerTest` + `ReleaseProfileTest` (3/3, 120 assertions, direct `flex:schema` install on `agency` without `--map` and full `StageOne` install on `cms`), bit-for-bit deterministic pair build (`cms` `65403e53...`, `agency` `a21b1b11...`), `vendor-verify`, full `qa` (Pint 2895, Rector, PHPStan L8 2577, deps 1602, Blade 41/41, unit 402/402, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (241/241), and `phpbench`.

### R-01: Key settings DTOs by module and class with idempotent replay (20da7e8c)

- Keyed `SettingsFormRegistry` DTO schemas by `(namespace, dtoClass)` with idempotent Octane replay, extracted shared `mergeSchema()` and `indexSchemaProperties()`, and replaced single-valued `dtoClassFor()` with `dtoClassesFor()`, `dtoSchemasFor()`, and `schemasFor()`.
- Added `JsonSchemaSettingsForm::buildSectionsForModule()` rendering one Filament `Section` per registered DTO/schema, and refreshed offline edition dist locks via `lock-editions.php`.
- Verified by `OpenRegistriesAndSlotsTest`, `SettingsClusterSearchTest` (2 sections with masked secret field, idempotent replay), full `qa` (Pint 2895, Rector, PHPStan L8 2577, deps 1602, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (242/242), and `phpbench`.

### R-08: Typed configuration for the extension package store (ea8dc1d3)

- Added `config/flex-extensions.php` (app and package), readonly `PackageStoreOptions(storageRoot, ?catalogRoot, trustFile)`, and container bindings in `ExtensionsServiceProvider`.
- Injected `PackageStoreOptions` + `$appBasePath` into `PackageStore` and removed all `getenv()` calls from `core/extensions/src` while preserving all path, symlink, and `0700` permission checks.
- Verified by `AssembledExtensionWorkerTest` (cached config subprocess with cleared `FLEXCMS_EXTENSION_*` env vars, plus `0755`/inside-`base_path()`/missing-catalog rejections), `vendor-verify`, full `qa` (Pint 2898, Rector, PHPStan L8 2578, deps 1603, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (244/244, 5,894 assertions), and `phpbench`.

### R-11: Remove undeclared legacy permission fallbacks (4c20d2c5)

- Removed all `sit.node` fallbacks and duplicate `AccessChecker::allowed()` lookups from `core/extensions/src/Access.php`, `core/extensions/src/Filament/Purchases.php`, and `packages/publication/src/Internal/PublicationAuthorizer.php`.
- Verified single-lookup behavior and real AzGuard allow/deny enforcement in `AssembledExtensionWorkerTest` and `AssembledPublishReleaseTest`; refreshed dist locks via `lock-editions.php`; full `vendor-verify`, `qa` (Pint 2898, Rector, PHPStan L8 2578, deps 1603, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (246/246, 5,933 assertions), and `phpbench` passed.

### R-14: Bearer-token agent guard for `/mcp/v1` (da6c9505)

- Added `AgentPrincipalIdentity`, optional `AiAgent` abilities, `CoreXAccessContextMapper` delegation to `staff_user`, `idn_agent_tokens` migration (SHA-256 `token_hash` only), `AgentTokenStore`, and stateless `AgentBearerGuard` (`mcp` guard).
- Locked `McpHttpController` strictly to `Auth::guard('mcp')->user()`, ignoring staff sessions and removing all `X-Agent-Client-Id` header trust.
- Verified by `AssembledMcpHttpAuthTest` and updated `AssembledOperationParityTest`; refreshed dist locks via `lock-editions.php`; full `qa` (Pint 2904, Rector, PHPStan L8 2584, deps 1609, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (250/250, 6,012 assertions), and `phpbench` passed.

### R-15: OIDC `exp`/`azp` enforcement and parse-before-cache JWKS (84d7d9a9)

- Required numeric `exp` claim and matching `azp` for multi-audience or `azp`-bearing ID tokens in `IdTokenVerifier`.
- Rewrote `JwksKeySet` to validate non-empty parsed key sets before writing to cache (on both cache miss and forced refetch), preserving previously cached valid keys on transient failures.
- Verified by `IdTokenVerifierAndJwksKeySetTest` (5/5, 19 assertions), refreshed dist locks via `lock-editions.php`, full `qa` (Pint 2905, Rector, PHPStan L8 2585, deps 1610, Blade 41/41, unit 408/408, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (250/250, 6,012 assertions), and `phpbench` passed.

### R-16: Single-use approval batch execution and hashed elicitation tokens (134b4795)

- Added forward-compatible migration `2026_12_30_000130_add_executed_status_to_sys_workflow_approvals.php` (adds `'executed'` to `sys_workflow_approvals_ck` and partial unique index `sys_workflow_approvals_token_uq`), without modifying `approved-compatibility.json`.
- Stored only `hash('sha256', $token)` in `elicitation_token` across `ApprovalBatchRepository` and `ElicitationUrlIssuer`, added atomic conditional `consume()` (`approved` -> `executed` inside `PublishRelease`'s transaction), scheduled `flex:approvals:expire` every 5 minutes (allowlisted in `SystemServiceProvider`), and wired `POST /admin/approvals/{batchId}/execute` + `PublishReleaseToolOperation::executeApproved()` while keeping `AiAgentPolicyGuard` strict.
- Verified by `CmsMcpAndCliTest`, `McpAiSecurityTest`, and `AssembledApprovalBatchExecutionTest` (real PG17 assembled app), refreshed dist locks via `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2909, Rector, PHPStan L8 2589, deps 1614, Blade 41/41, unit 408/408, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (251/251, 6,103 assertions), and `phpbench` passed.

### R-18: Verify block releases on activation and `flex:doctor` instead of per-request (46402bb7)

- Added web-agnostic `DoctorCheck` contract in `core/foundation`, wired deduplicated tagged checks into `flex:doctor`, and registered `BlockReleaseDoctorCheck` and `RetainedReleaseDoctorCheck`.
- Split runtime checksum-only loading (`verifyArtifacts: false`) from full artifact verification (`compile()` / `verifyActive()` / `verifyAll()`) in `BlockRegistry`, `BlockReleases` (preserving sorted `retained` root maps in `active.php`), and `PersistentReleaseStore`; skipped per-request SHA-256 rehashing in `RenderPage` for `RenderMode::Public` while retaining per-render checks for `RenderMode::Preview`.
- Verified by `RenderPagePerformanceAndTamperTest` and `BlockReleaseCommandTest` (cold public render reads no file outside rendered views; tampering in active, retained, and persisted releases caught by `flex:doctor`; edited cache rejected with `registry_checksum_mismatch`), refreshed dist locks via `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2912, Rector, PHPStan L8 2592, deps 1616, Blade 41/41, unit 408/408, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (252/252, 6,142 assertions), and `phpbench` passed.

### R-19: Require `AccessChecker` and `Principal` across all authorization paths (1aa235d1)

- Added `Principal::system()` factory and caught `SubjectNotAcceptedException` in `PanelAccessChecker::decide()` so unaccepted subject types fail closed with `AccessDecision::Deny`.
- Extracted read-only `ReferenceReader` for `CompareImpact`, removed every `instanceof AccessChecker` from `core/` and `packages/`, and made `AccessChecker` and `Principal` strictly required across `SaveDraft`, `SealRevision`, `ContentAuthorizer`, `PublicationAuthorizer`, `UpdateSeoMetaOperation`, `ChatManager`, `MediaPickerController`, `Inbox`, `MediaController`, and `LocalOperationExecutor`.
- Verified by `AuthorizationStrictnessArchTest`, `AssembledAuthorizationEnforcementTest` (real PG17 + AzGuard), refreshed dist locks via `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2915, Rector, PHPStan L8 2595, deps 1619, Blade 41/41, unit 408/408, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (253/253, 6,169 assertions), and `phpbench` passed.

### R-20: Atomic, restartable, size-bounded SiteBundle import (3a92d2e2)

- Added `config('flexcms.bundle.{max_unpacked_bytes,max_blob_bytes,max_section_bytes}')` enforced on declared ZIP entry sizes, declared `media/data.json` `sizeBytes`, and streamed bytes before reading entries or writing to PostgreSQL.
- Streamed media blobs through temporary files on export (`ZipArchive::addFile()`, closed before temp cleanup) and import; made `IdRemapper` serializable (`toArray`/`fromArray`); persisted `checkpoint.{idMap,completedSections,latestRevisions}` atomically inside each section transaction in `bnd_jobs.report` (preserving checkpoints across `markFailed`/`markCompleted`), added auto-resume (`findIncompleteImportJob()`), `job_bundle_mismatch` (409), idempotent replay on completed jobs, and `--job=` on `flex:bundle:import`.
- Verified by `AssembledBundleImportTest` (real PG17 assembled app with `SIGKILL`ed child process after `documents`, mid-run failure resume + mismatch guard, and oversized compressible archive refusal before any write), `SiteBundleRoundTripTest` (5/5 Bundle tests, 245 assertions), `vendor-verify`, full `qa` (Pint 2916, Rector + `--clear-cache`, PHPStan L8 2596, deps 1620, Blade 41/41, unit 408/408, arch, octane, templates, `ci-pins`), `pg` (256/256, 6,318 assertions), and `phpbench` passed.

### R-21: Concurrent `StageOne` pipe draining, capture cap, and deadline timeout (693beafb)

- Replaced sequential `stream_get_contents()` reads in `bootstrapper/src/StageOne.php` with non-blocking `stream_select()` draining (`drainProcess()`), zero framework/vendor imports (`StageOneZeroDepArchTest` clean).
- Capped captured bytes per pipe (`DEFAULT_MAX_CAPTURE_BYTES = 262_144`) while draining continuously to prevent pipe-buffer deadlocks, failed closed with `stage1_output_limit_exceeded` on stdout truncation, and enforced an overall wall-clock deadline (`DEFAULT_TIMEOUT_SECONDS = 300.0`, including after early pipe close) that sends `SIGTERM` then `SIGKILL` and throws `stage1_timeout`.
- Verified by `StageOneProcessTest` (4/4), `StageOneZeroDepArchTest` (2/2), `FullInstallerTest` (1/1, 88 assertions), `vendor-verify`, full `qa` (Pint 2917, Rector + `--clear-cache`, PHPStan L8 2597, deps 1621, Blade 41/41, unit 412/412, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (256/256, 6,318 assertions), and `phpbench` passed.

### R-22: Release-scoped framework caches and host-configured cache/queue drivers (5730fb96)

- Validated `host.release` (`validateReleaseId()`) and optional `host.cache`/`host.queue` (`driverName()`, defaulting to `array`/`sync`) in `core/setup/src/Host.php`, failing closed on invalid values.
- Scoped `APP_SERVICES_CACHE`, `APP_PACKAGES_CACHE`, `APP_CONFIG_CACHE`, `APP_ROUTES_CACHE`, and `APP_EVENTS_CACHE` under `shared/storage/bootstrap/<release>/` (set in `putenv`, `$_ENV`, and `$_SERVER`), created `framework/cache/data` and `bootstrap/<release>`, passed `cache.default`/`queue.default` from the host document into `LoadConfiguration`, and refreshed offline dist locks via `lock-editions.php`.
- Verified by `HostReleaseCacheIsolationTest` (subprocess release switch `r1` -> `r2` loads new provider despite cached `r1`, driver defaults and overrides, fail-closed validation), `FullInstallerTest`, `vendor-verify`, full `qa` (Pint 2918, Rector, PHPStan L8 2598, deps 1622, Blade 41/41, unit 412/412, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (259/259, 6,356 assertions), and `phpbench` passed.

### A-03: Enforce trust root validity window and warn 30 days ahead in `flex:doctor` (0f717a08)

- Validated `validFrom < validUntil` in `TrustRoots::__construct()` and added `validFromAt()`, `validUntilAt()`, `isNotYetValidAt()`, `isExpiredAt()`, `isExpiringWithin()` (`EXPIRY_WARNING_DAYS = 30`), and `assertValidAt()` with zero framework/vendor imports (`StageOneZeroDepArchTest` clean).
- Enforced validity windows in `EnvelopeVerifier::verify()` and `ReleaseVerifier::verify()` for new releases, receipts, deliveries, and packages while keeping already-installed local artifacts verifiable (`allowExpiredRoot: true` / `offlineLocalCopy: true`) and allowing dual-signed rotation away from an expired root.
- Added `DoctorWarningCheck` SPI and `TrustRootsDoctorCheck` (wired in `SystemServiceProvider` and `DoctorCommand`, with `flexcms.trust_roots_path` set in `config/flexcms.php` and `Host::application()`), warning 30 days ahead (exit 0) and failing on expired / not-yet-valid roots (exit 1); refreshed offline dist locks via `lock-editions.php`.
- Verified by `TrustRootValidityWindowTest` (43/43 Trust unit tests, 269 assertions), `AssembledTrustRootValidityTest` (real PG17 assembled app), `vendor-verify`, full `qa` (Pint 2922, Rector, PHPStan L8 2602, deps 1625, Blade 41/41, unit 416/416, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (261/261, 6,399 assertions), and `phpbench` passed.

### A-02: Reduce `core/sdk` to consumed contracts (3610e33d)

- Removed 34 unconsumed / CRM-only `Flex\Sdk\*` contracts with zero compatibility shims (owner-approved for FLEXCRM follow-up): `Access/{FieldAccessMode,PermissionCatalogContributor,PermissionDefinition,RolePresetGrant}`, `Attributes/{ExposeMcp,ExposeRest,ExposeWire,FromQuery,FromRoute,HitlPolicy,HttpMethod,IdempotencyPolicy,RequiresEntitlement,RequiresPermission}`, `Entity/{EntityAccessDecision,EntityAccessRequestItem,EntityRef,EntitySummaryItem,EntityTypeContributor,EntityTypeDescriptor,EntityTypeKey,RetentionProfile}`, `Events/ConsumerRegistration`, `Hierarchy/LtreePathCodec`, `Operations/JsonSchemaValueObject`, `Settings/{CascadeEvaluator,CrmSettingsHierarchy,ModuleSettingsContributor,SettingDefinition,SettingOverrideLayer,SettingsScopeLevel}`, and `ValueObjects/{DateRangeValue,MoneyString,UuidV7}`.
- Kept the 8 consumed contracts (`Attributes/AllowInTransaction`, `Placements/{AppPlacementDescriptor,PlacementSlot,PlacementSurfaceMode,WithPlacements}`, `Settings/{CmsSettingsHierarchy,SettingsDtoContract,SettingsScopeHierarchy}`), inlined 3 validation regex constants in `AppPlacementDescriptor`, updated `SdkZeroFrameworkArchTest` to enforce exact file set equality, and refreshed offline dist locks via `lock-editions.php`.
- Verified by `SdkZeroFrameworkArchTest`, `SdkContractsTest`, `CorePackagesSmokeTest`, `vendor-verify`, full `qa` (Pint 2888, Rector, PHPStan L8 2568, deps 1591, Blade 41/41, unit 415/415, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (261/261, 6,399 assertions), and `phpbench` passed.

### R-02: Remove hard-coded module menu and shared `NavigationRegistry` rebuild (1e6fcd70)

- Deleted `PanelContributionRegistry::navigationMenu()` and `navigationForPanel()`; simplified `AdminPanelProvider::navigationGroups()` to read directly from the shared `NavigationRegistry`.
- Converted `AdminPanelProgressiveDisclosureTest` to `AssembledAppTestCase` (verifying shared registry, `filamentNavigationItems('admin')`, runtime feature toggle on the same `NavigationItem` instances, Octane `reset()`, and AzGuard permission gating on `seo.overview`); updated `PanelContributionRegistryTest` and `PlatformEndToEndJourneysTest` (`J06`).
- Refreshed offline dist locks via `lock-editions.php`; zero `navigationMenu`/`navigationForPanel` references remain; `vendor-verify`, full `qa` (Pint 2888, Rector + `--clear-cache`, PHPStan L8 2568, deps 1591, Blade 41/41, unit 415/415, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (263/263, 6,460 assertions), and `phpbench` passed.

### R-03: Index surface features by class in `PanelContributionRegistry` (1f79b50c)

- Added `$surfaceFeatures` and `$panelSurfaceFeatures` maps in `PanelContributionRegistry::register()` covering `resources`, `pages`, `widgets`, and `clusters` with first-wins semantics (`array_key_exists`, preserved across Octane `reset()`), replacing the linear scan in `isSurfaceFeatureEnabled()` with an O(1) lookup.
- Verified by `PanelContributionRegistryTest` (18/18, 199 assertions), `tests/Feature/Filament` (22/22, 1,394 assertions on real PG17 assembled app), refreshed offline dist locks via `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2888, Rector + `--clear-cache`, PHPStan L8 2568, deps 1591, Blade 41/41, unit 416/416, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (264/264, 6,473 assertions), and `phpbench` passed.

### R-04: Wire `flex:make:admin-page` into `PanelContribution` and validate `flex:make:module` layers (b6ef2d1e)

- Restricted `flex:make:module --layer` strictly to `foundation|platform|cms` (exiting non-zero with the allowed list before creating any directory) and added `layer` to `--json` output.
- Updated `flex:make:admin-page` to validate `--module`/`--group`/`--view-prefix` and emit a matching `<Base>PanelContribution` declaring `pages` and `navItems` with `NavTarget::page()`.
- Verified by `PublishAdminAssetsTest` (11/11) and `AdminKitMakeCommandsTest` (real PG17 assembled app booted with the generated contribution before AzGuard freezes its catalog: zero warnings, hidden when unauthenticated, visible with `/admin/audit-report` URL for granted site owner), refreshed offline dist locks via `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2889, Rector + `--clear-cache`, PHPStan L8 2569, deps 1592, Blade 41/41, unit 416/416, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (266/266, 6,531 assertions), and `phpbench` passed.

### R-05: Escape LIKE wildcards and derive settings URLs via `NavTarget` in global search (171a86fc)

- Added optional `?NavTarget $target = null` and `resolveTarget()` on `SettingsContribution`, defaulting to `NavTarget::page(SettingsOverviewPage::class, ['search' => $this->key])`.
- Added single-pass `FlexGlobalSearchProvider::escapeLikePattern()` (`\`, `%`, `_`) before building `ILIKE` patterns in `searchScopedResource()`, scoped `searchSettings()` by `$panel->getId()`, and replaced all literal `/admin/settings` URLs with `NavTarget::resolveUrl($panelId)`.
- Verified by `FlexGlobalSearchProviderTest` (19/19 Panels unit tests, 206 assertions) and `GlobalSearchHardeningTest` (real PG17 assembled app across `/admin` and `/backoffice` panels: `%`, `_`, `\` match only literal characters; settings URLs follow panel path and custom `NavTarget`), refreshed offline dist locks via `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2890, Rector + `--clear-cache`, PHPStan L8 2570, deps 1593, Blade 41/41, unit 417/417, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (268/268, 6,583 assertions), and `phpbench` passed.

### R-06: Replace sleep race with explicit barriers in `RestrictionJournalHardeningTest` (d581b579)

- Audited `core/system/src/Recovery/RestrictionJournal.php` and ruled out any locking race in `core/system` (all mutations serialize via `flock(LOCK_EX)` on `journal.lock` + `AtomicFile::write()`).
- Replaced `usleep(250000)` / wall-clock assertions with explicit file barriers across two child processes and a non-blocking `LOCK_EX | LOCK_NB` probe, and added `test_simultaneous_advance_epoch_and_begin_preserve_chain_regardless_of_winner()`.
- Verified by 50/50 consecutive passes, `vendor-verify`, full `qa` (Pint 2890, Rector + `--clear-cache`, PHPStan L8 2570, deps 1593, Blade 41/41, unit 418/418, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (268/268, 6,583 assertions), and `phpbench` passed.

### R-17: Remove unused `LocaleContext` singleton and binding (8baef084)

- Deleted `core/intl/src/Locale/LocaleContext.php`, removed its fixed-`'en'` singleton binding from `IntlServiceProvider`, and dropped its stale path from `rector.php`.
- Verified zero `LocaleContext` references remain across `core/`, `packages/`, `app/`, `config/`, `editions/`; `CoreStandardizationTest` (4/4), `AssembledIntlLocaleTest` (real PG17 assembled app: `LocaleResolver` follows `ExecutionContext::$locale` dynamically across `'ru'` and `'en-US'`), refreshed offline dist locks via `lock-editions.php`, full `qa` (Pint 2890, Rector + `--clear-cache`, PHPStan L8 2570, deps 1593, Blade 41/41, unit 418/418, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (269/269, 6,599 assertions), and `phpbench` passed.

### R-23: Unify topology under `runtime.topology` and app id under `flexcms.app_id` (cb81f2d0)

- Removed `runtime.app_id` (`FLEX_APP_ID`) from `config/runtime.php` and `AppBootstrap`, trimmed `config/topology.php` strictly to `routes` and `profiles` (removed `mode`, `apps`, `handlers`), and updated `CompileTopologyCommand` and `OperationBusRegistrar` to read only `runtime.topology`.
- Verified zero `topology.mode`/`runtime.app_id`/`FLEX_APP_ID` references remain; `OperationBusTest` + `AppBootstrapAndTopologyTest` (13/13), `AssembledRuntimeConfigTest` (real PG17 assembled app), refreshed offline dist locks via `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2891, Rector + `--clear-cache`, PHPStan L8 2571, deps 1594, Blade 41/41, unit 418/418, arch 71/71, octane 14/14, templates 3/3, `ci-pins`), `pg` (270/270, 6,617 assertions), and `phpbench` passed.

### R-25: Require `ResolvePage` dependencies and remove service location in publication/render (2febde59)

- Required non-nullable `DocumentRepository`, `BlockRegistry`, `BlockHydrator`, and `PageAssembler` on `ResolvePage`, deleted `?Closure $revisionLoader` and the unrendered JSON fallback path, and removed all `function_exists('app')` (and non-Filament `app()`) service location across `packages/publication/src` and `packages/render/src` with full DI wiring in `PublicationServiceProvider`.
- Verified zero `function_exists('app')` remains in `packages/publication/src` and `packages/render/src`; removed unused `$storeName` param in `PersistentReleaseStore`; added `PublicationNoServiceLocationArchTest`; verified `BlockReleaseCommandTest` (503 / `BlockReleaseUnavailableException` without active block release), `vendor-verify`, full `qa` (Pint 2892, Rector + `--clear-cache`, PHPStan L8 2572, deps 1595, Blade 41/41, unit 418/418, arch 74/74, octane 14/14, templates 3/3, `ci-pins`), `pg` (270/270, 6,618 assertions), and `phpbench` (16/16) passed.

### R-26: Declare Octane worker state in package providers instead of `config/octane.php` (347b008a)

- Reduced `config/octane.php` `flush` strictly to `[WorkerStateRegistry::class]` (removing 11 hand-listed package classes); kept `SiteCapabilities` request-scoped (`$app->scoped()`).
- Added AST arch test `OctaneSafetyArchTest::test_every_resettable_singleton_is_registered_in_worker_state_registry_by_a_provider()` and PG17 assembled-app test `tests/Feature/Core/AssembledOctaneStateTest.php`; verified `vendor-verify`, full `qa` (Pint 2893, Rector + `--clear-cache`, PHPStan L8 2573, deps 1596, Blade 41/41, unit 418/418, arch 75/75, octane 15/15, templates 3/3, `ci-pins`), `pg` (272/272, 6,666 assertions), and `phpbench` (16/16) passed.

### R-30: Remove all legacy `corex` naming with zero compatibility shims (a5881155)

- Renamed 21 files (3 root configs, 15 package configs, `CoreX.php` → `Flex.php`, `CoreXAccessContextMapper.php` → `FlexAccessContextMapper.php`, `CoreXTenantContextBridge.php` → `FlexTenantContextBridge.php`) and replaced every legacy `corex` identifier, config key, env var, command, view namespace, route name, header, URN, CloudEvent attribute, docblock tag, and comment across 283 files with zero shims.
- Regenerated offline dist locks via `lock-editions.php`, added `tests/Arch/ZeroCorexNamingArchTest.php` (negative-guard files only), and verified `composer validate --no-check-publish`, `route:cache`/`config:cache`, `vendor-verify`, full `qa` (Pint 2894, Rector + `--clear-cache`, PHPStan L8 2574, deps 1597, Blade 41/41, unit 418/418, arch 76/76, octane 15/15, templates 3/3, `ci-pins`), `pg` (272/272, 6,666 assertions), and `phpbench` (16/16) passed.
