# Architecture Backlog

Priorities: `P0` broken or unsafe in production, `P1` structural, `P2` hygiene. Mark finished items `DONE <sha>`.

Standard verification (`QA`): `composer analyse && composer lint:check && composer refactor:check && composer deps && composer test:unit && composer test:arch`

## Target Architecture

The package reviews found few weak classes. The structural problem is that several concepts have two or three implementations, and the one described in `AGENTS.md` is often not the one that runs. Each item below names the single survivor. Do not add a new abstraction where the survivor can be extended.

Counts come from a static name search and from booting the assembled app on 2026-12-31. Repeat the search before deleting anything.

### Execution order

1. **T-01**, first, because its gate exposes composition faults that package tests cannot see.
2. **Working product:** R-29 with R-10, then R-12, R-13, R-07, A-01.
3. **One model each:** T-02, T-06, T-03, T-04 (with R-24), T-05. Order matters: T-06 removes the duplicate callers that T-03 and T-04 would otherwise have to migrate.
4. **Remaining P1:** R-28, R-01, R-08, R-11, R-14, R-15, R-16, R-18, R-19, R-20, R-21, R-22, A-03.
5. **P2:** the rest, A-02 included.

Decisions: where an item lists options, its **Recommended** option is accepted, except for removal of public SDK types (A-02), which needs the owner's confirmation.

### T-01 (done) Every package belongs to a composition that is booted in tests (a54f88e0)
- **Facts:** 15 of 38 packages were not registered in `bootstrap/providers.php`. Now every `core/*/composer.json` and `packages/*/composer.json` declares `extra.flexcms.kind` (`library` for 5, `module` for 33), `core/operations` declares its provider, `app/Composition/{Edition,Composition,Compositions}.php` defines typed compositions for `platform-core`, `cms`, and `agency` plus 7 optional capabilities, and `bootstrap/providers.php` returns `Compositions::providersForBootstrap()`.
- **Fixed along the way:** `BlockRegistry` binds unconditionally and throws `BlockReleaseUnavailableException` when no release is active; `OperationPipeline` throws `DomainException('operation_pipeline_hooks_unbound')` when `PipelineHooks` is unbound; `ScheduledReleasePlanner` binds in `PublicationServiceProvider::boot()` only when `WakeupScheduler` is bound; `AccessIntegrationRegistrar::boot()` uses `configurePanels()` so panel-less `platform-core` boots cleanly; `SchedulerSchemaSets` and `WorkflowSchemaSets` declare `SchemaLifecycle::Platform` for `sys_*` tables; `RecordSchema` prunes indexes dropped by later migrations in the same release recording; 2 dead `\Internal\` files removed (`MessageReceiptIdentity`, `MetricAttributes`).
- **Gate 1:** `tests/Feature/Core/EditionCompositionBindingsTest.php` boots all three editions and resolves every `Flex\` binding (only 4 runtime/auth/cell-state bindings exempted with explicit reasons and expected exception types).
- **Gate 2:** `tests/Arch/CompositionReachabilityArchTest.php` asserts every package declares `kind`, every module belongs to a composition, `bootstrap/providers.php` matches `Compositions::providersForBootstrap()`, and zero `\Internal\` classes in shipped edition modules are unreachable.
- **Accept:** both gates run in CI for all three editions.

### T-02 (done) One ambient context (dfa18ae6, f21215ec, f1a1aede)
- **Facts:** CMS code runs on `ExecutionContext`; platform packages run on `DataScope` built from `TenantContextResolver`. The two are not connected: `ContextRegistrar` binds the resolver without `ContextStateHolder`, and in the assembled app it returns the constant account `00000000-0000-7000-8000-000000000000`. Notifications, search, scheduler and custom fields would therefore see one account and no site, whatever site is active. `packages/publication` adds a third type, `Internal\ScopeContext`, and has 171 untyped `object $scope`-style parameters; `packages/forms` has 19 and `core/extensions` 22.
- **Survivor:** `ExecutionContext` is the only ambient context. `DataScope` stays as its durable projection for stored work and messages, built by one factory.
- **Change:** a `TenantContextResolver` that reads `ContextStateHolder` (tenant is the account, site is the workspace) and fails closed when nothing is bound, except in explicitly unscoped console work. Replace every `object $scope`, `$ctx` and `$viewer` with `ExecutionContext` and `Principal`; delete `Publication\Internal\ScopeContext`, `ContentBridge` shims and `Forms\Internal\FormScope`.
- **Risk:** stored rows keyed by the constant account. No installation could be completed before this branch, so no data migration is needed; state this in the commit.
- **Accept:** an assembled test writes a notification, a setting and a scheduled wakeup on site A, and none is visible on site B. An arch test forbids untyped context parameters.

### T-03 (done) One operation path for HTTP, CLI, MCP and the panel (d5bd8efa, fddd1fd1)
- **Part 1 (`d5bd8efa`):** ported monotonic deadline admission (`504 operations.deadline_exceeded`, 151ms Wire receiver budget) to `OperationBus` and `WireBusTransport`, ported ModularBox Tx1 `SET LOCAL ROLE "<prefix>_runtime"` to `LocalBusTransport`, decoupled `core/wire` from `core/sdk` (`WireDeadlineBudget::fromDeadlineNs`), deleted `core/runtime/src/Operations/*` (15 files), and deleted owner-approved duplicate SDK types (`Flex\Sdk\Attributes\Operation`, `Flex\Sdk\Operations\OperationContext`, `Flex\Sdk\Operations\OperationDescriptor`).
- **Part 2 (`fddd1fd1`):** added single `Flex\Foundation\Invocation\Attributes\Operation` attribute and `StaffPrincipalLookup` contract (implemented by `StaffUserPrincipalLookup` in `core/identity`); extended `ModuleDiscoverer` and `OperationRegistry` (added `find()` and automatic `deriveInputRules()` from `inputSchema`); added real `AccessCheckerOperationAuthorizer`, `DefaultClientScopeAuthorizer`, `AuthenticatedPrincipalResolver`, composition-module activation short-circuit (`Core`/`Official` checked before `ModuleRegistry::isActive()`), unified `OperationAuditLogger` wired into `OperationBus` (both `allowed` and `denied`), public `ClientInvocationContext`, and thin CLI adapter `flex:op:run` (`RunOperationCommand`); annotated all 13 Content & Publication operations with `#[Operation]` + `OperationHandler`, registered them in `ContentModule` and `PublicationModule`, and refactored `CmsMcpServerFactory` into a thin loop over `OperationRegistry::all('v2')` dispatching via `OperationBus`.
- **Accept:** verified by `AssembledOperationParityTest` (2/2 on real PG17 assembled app, zero container doubles), `CmsMcpAndCliTest` (2/2), `OperationParityTest` (2/2), fresh-checkout run without `bootstrap/cache/flex-modules.php`, full `qa`, `pg` (235/235), and `phpbench`: HTTP (`/api/v2/cms/pages`), MCP (`/mcp/v1`), and CLI (`flex:op:run`) return identical results, identical 403 denials, identical AI-agent dual-identity denials, and matching `sys_audit_log` rows across channels `['cli', 'http', 'mcp']`.

### T-04 (done) Published events are never delivered (442348cf)
- **Facts:** publication and forms now write `publication.released` v1 and `forms.submission.received` v1 to `sys_outbox_events` in their business transactions, and `flex:events:work` delivers them reliably to every subscribed consumer.
- **Done:** added multi-consumer fan-out `ClassicOutboxDispatcher::dispatch()` (per-consumer receipts recorded immediately on each consumer's success; acks only when all subscribed consumers have receipts or when 0 subscribe; retries skip already-receipted consumers; removed dead `@phpstan-ignore` via `assertOutsideTransaction()` helper). Added `OutboxEventConsumer`, `OutboxHealthReader`, `EventConsumerDescriptor`, `EventConsumerRegistry` (reads `flex-modules.php` with offline `ModuleDiscoverer` fallback), `OutboxEventProcessor` (reconstructs and enters event `ExecutionContext`), `SqlOutboxHealthReader`, `DistributedBrokerPublisherConsumer` (wildcard consumer registered when `DurableMessagePublisher` is bound), and `WorkEventsCommand` (`flex:events:work {--once} {--limit=50} {--lease=30} {--sleep=1} {--database=} {--json}`). Removed broken `RelayOutbox` (`corex:messaging:relay`), scheduled `flex:events:work --once` every minute (`withoutOverlapping()`), added `flex:events:work` to `SystemServiceProvider` write barrier, and surfaced `failedOutboxEvents` / `outbox_failed_events` in `flex:doctor`. Wired `WarmPublishedPageConsumer` and `IndexPublishedPagesConsumer` (`PublishedPageSearchService` cache-backed lookup) in `PublicationModule`, and `DeliverFormSubmissionConsumer` in `FormsModule` (R-24).
- **Accept:** verified by `AssembledOutboxDeliveryTest` (4/4 on real PG17 assembled app, zero outbox/publication/forms/context doubles, fresh checkout without `bootstrap/cache/flex-modules.php`): publishing a page warms `PageCache` and populates search index cache; 2-consumer fan-out runs the healthy consumer once and retries only the failed consumer inside the event's `ExecutionContext` and `TenantContextResolver`; unsubscribed events ack immediately; exhausted events move to `failed` and fail `flex:doctor`; form submission commits atomically with outbox and delivers notification exactly once across replay. Full `qa` (Pint 2907, Rector, PHPStan L8 2589, deps 1615, Blade 41/41, unit 402/402, arch 69/69, octane 14/14, ci-pins), `pg` (239/239 including `FullInstallerTest`), and `phpbench` passed.

### T-05 (done) One module registry and one module state (54af5caa)
- **Facts (resolved):** unified discovery via `FlexPackmanModuleDiscovery` feeding Packman's `ModuleRegistry` from Flex's `ModuleDiscoverer` (filtering `WithPanels` to Packman `PanelProvider` implementations and removing the unused D9-violating `site.site` Entity extender from `SiteModule`), yielding 21 Packman manifests and 20 Flex modules.
- **Survivor:** Flex's registry for composition, Packman's `ModuleLifecycle` and `mod_modules` for state.
- **Change:** made `ModuleStateStore` read-only backed by `PackmanModuleStateStore` + `ModuleCompositionPolicy` (treating `DiscoverySource::Core`/`Official` and `'flexcms/foundation'` as always active); deleted `DatabaseModuleStateStore`, `InMemoryModuleStateStore`, `TransactionalModuleManager`, and `RepairModuleCommand`; removed dead `'degraded'` branch from `EnsureModuleActive`; delegated `OperationsBindingsRegistrar::isCompositionModule()` to `ModuleCompositionPolicy`; filtered outbox event consumers in `OutboxEventProcessor` by `ModuleStateStore::isModuleActive()`; confirmed `RunInstall` `Step::Module` already checks composition without reading `mod_modules`.
- **Lifecycle/build fixes uncovered on real PG17:** added `BoxedLifecycleInventory` + `LifecycleCatalogue::expectedOwners()` provider filtering, added `BoxedSavedViewInventory`, fixed `sys_settings` column `'key'` -> `'setting_key'` in `CoreModuleReferences`, and purged host-copied `bootstrap/cache/{modules,flex-modules,config,packages,services,routes-*}.php` inside `tools/release/build-editions.php` before `modules:compile`.
- **Accept:** verified by `AssembledModuleStateTest` (real PG17 Packman schema `mod_modules`/`mod_records`/`mod_lifecycle_log`, disabling an extension blocks routes, operations, and outbox event consumers on the next request), rewritten `OctaneModuleStateEpochTest` and `TransactionalDdlRollbackTest`, `AssembledOutboxDeliveryTest`, `OctaneWorkerIsolationTest`, `lock-editions.php`, `vendor-verify`, full `qa` (Pint 2909, Rector, PHPStan L8 2591, deps 1616, Blade 41/41, unit 402/402, arch 69/69, octane 14/14, ci-pins), `pg` (241/241 including `FullInstallerTest` for `cms` and `agency`), and `phpbench`.

### T-06 (done) Remove parallel implementations in the CMS packages (c7ba7933, 3e9bef66, 495a86a3)
- **Part 1 (`c7ba7933`):** added `PublishReleaseObserver`, unified `PublishRelease` onto single `handle()` transaction (removed `publishCandidate()` and closure hooks), deleted uncalled `PrepareRelease::prepareFromDocuments()`, and split `CompareImpact` into `Internal\{CandidateGraphValidator,ReferenceParityChecker,PageImpactComparator}`. Verified by `AssembledPublishReleaseTest` (3/3 on real PG17 app+control clusters).
- **Part 2 (`3e9bef66`):** unified `SaveDraft` and `SealRevision` onto one public service each (`Flex\Content\{SaveDraft,SealRevision}` with `Internal\{RawDraftPersistence,RawRevisionPersistence}`), deleted `packages/content/src/Editing/{SaveDraft,SealRevision}.php`, deleted unreached `HistoricalSnapshotLoader.php`, `InspectorEvaluator.php`, and `tests/Fixtures/Inspector/`, and wired `ProposalImporter`/`ProposalDiffBuilder`/`ProposalPhpAstVerifier` into `flex:blueprint:import-proposal`. Verified by `ImportBlueprintProposalCommandTest` (3/3 on `AssembledAppTestCase`).
- **Part 3 (`495a86a3`):** consolidated duplicate admin screens (`PagesPage` -> `PageResource`, `PageEditorPage` + `content.editor.open` -> `EditPageRecord`, `RedirectsPage` -> `RedirectResource`, `ExtensionsPage` -> `ExtensionResource`), deleting 4 duplicate classes and 5 views; extracted `EditorSlotCoordinator` and `EditorSessionController` from `EditPage`; moved UUID-or-handle route binding to `Document::resolveRouteBindingQuery()`; added AzGuard `MapsAssignmentScope`/`ProvidesAssignmentScope`/`ContextAware` + `site()` relation to `Redirect`; converted `ExtensionResource`/`ListExtensions` to fail-closed installation-scoped array-backed table matching AzGuard's pattern for installation-wide resources; aligned custom Filament action names (`create`, `view_any`, `view`, `update`) with AzGuard abilities and removed default form actions on `EditPageRecord`. Verified by `SingleEntryPointScreensTest` (2/2, 51 assertions, zero AzGuard warnings), full `qa`, `test:octane`, `pg` (233/233), and `phpbench`.

## Ready for Implementation (Routine / Localized)

### R-01 (done) Settings DTOs overwrite each other per module (20da7e8c)
- **Files:** `core/panels/src/Registries/SettingsFormRegistry.php`, `core/admin-kit/src/Components/JsonSchemaSettingsForm.php`, `tests/Unit/Core/Panels/OpenRegistriesAndSlotsTest.php`, `tests/Feature/Filament/SettingsClusterSearchTest.php`.
- **Done:** keyed `SettingsFormRegistry` DTO schemas by `(namespace, dtoClass)` (`$dtoSchemas`), made `registerDto()` idempotent on replay, extracted shared `indexSchemaProperties()` + `mergeSchema()`, replaced single-valued `dtoClassFor()` with `dtoClassesFor()`, `dtoSchemasFor()`, and `schemasFor()` (keeping merged `schemaFor()`), and added `JsonSchemaSettingsForm::buildSectionsForModule()` rendering one Filament `Section` per registered DTO/schema. Refreshed offline dist locks via `lock-editions.php`.
- **Accept:** verified by `OpenRegistriesAndSlotsTest` (two DTOs preserved, merged properties, foundation flags, and idempotent Octane replay), `SettingsClusterSearchTest` (2 distinct `Section`s rendered with password-masked secret field and replay leaves count unchanged), full `qa` (Pint 2895, Rector, PHPStan L8 2577, deps 1602, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (242/242, 5,860 assertions), and `phpbench`.

### R-02 (P2) Remove the hard-coded module menu
- **Files:** `core/panels/src/Registries/PanelContributionRegistry.php::navigationMenu()`, `navigationForPanel()`; `AdminPanelProvider::navigationGroups()`.
- **Problem:** `navigationMenu()` names store/forms/chat inside a surface-agnostic package and only tests call it; `navigationGroups()` rebuilds a registry that already exists.
- **Target:** delete `navigationMenu()`, assert on `NavigationRegistry::filamentNavigationItems()` in `AdminPanelProgressiveDisclosureTest` and `PlatformEndToEndJourneysTest`; read groups from the shared `NavigationRegistry`.
- **Verify:** `composer test:pg:filament` and QA.

### R-03 (P2) Index surface features by class
- **File:** `core/panels/src/Registries/PanelContributionRegistry.php::isSurfaceFeatureEnabled()`.
- **Target:** build `array<class-string, string>` in `register()` in place of scanning every contribution per check. Same result when a class is contributed twice (first wins).
- **Verify:** `vendor/bin/phpunit tests/Unit/Core/Panels` and QA.

### R-04 (P2) `make:admin-page` leaves the page unreachable; `make:module` offers an unknown layer
- **Files:** `core/admin-kit/src/Console/MakeAdminPageCommand.php`, `MakeModuleCommand.php`.
- **Target:** print or generate the `PanelContribution` entry (`pages` and `navItems` with `NavTarget::page()`); limit `--layer` to `foundation|platform|cms`.
- **Accept:** an invalid layer exits non-zero with the allowed list; a generated page appears in `filamentNavigationItems()`.

### R-05 (P2) Escape LIKE wildcards and derive the settings URL in global search
- **Files:** `core/panels/src/Search/FlexGlobalSearchProvider.php`, `core/panels/src/Data/SettingsContribution.php`.
- **Target:** escape `\`, `%`, `_` before building the pattern; take the settings URL from `NavTarget`, not the literal `/admin/settings`.
- **Accept:** searching `%` matches only literal percent signs; the panel path can change without breaking results.

### R-06 (P2) Flaky `RestrictionJournalHardeningTest`
- **Test:** `test_advance_epoch_serializes_with_lock_and_preserves_chain_on_concurrent_begin`; it failed intermittently before any audit change ("Cannot advance restriction journal epoch on unverified checkpoint").
- **Target:** replace timing assumptions with an explicit barrier between the two processes. First rule out a real race in `core/system`.
- **Accept:** 50 consecutive runs pass.

### R-07 (done) The extension worker rejects every request (28c8615c)
- **Files:** `core/extensions/src/Console/RunRequests.php`, `ApplyPackage.php`, `ExtensionsServiceProvider.php`, `core/setup/src/SetupServiceProvider.php`, `tests/Feature/Extensions/AssembledExtensionWorkerTest.php`.
- **Done:** made `EnsureHandler` a required constructor dependency of `ApplyPackage` (explicitly bound in `ExtensionsServiceProvider`) and refused claims without non-empty `subject_id`; updated `RunRequests` (`flex:extensions:run`) to resolve `--installation`/`--epoch` with fallback to `ConfiguredInstallation` (failing closed with `missing_installation_or_epoch`), build `ExecutionContext` from the claim, resolve the requesting `StaffUser` (scoped by `installation_id`, implementing `RevocablePrincipal` so deactivation revocation is enforced rather than bare `Principal::staff()`), and execute inside `ExecutionContextRunner::run(..., new Purpose('extensions:apply'))` + `WorkAuthentication::run($actor, ...)`. Bound `SetupPhysicalBindingVerifier` as `PhysicalBindingVerifier` in `SetupServiceProvider` so `GuardedModuleLifecycle` and `DeploymentHealth` have a real topology-aware verifier in non-tenancy editions. Updated isolated extension Capsule tests to pass `EnsureHandler` and refreshed edition dist pins.
- **Accept:** verified by `AssembledExtensionWorkerTest` (7/7, 127 assertions, zero container doubles on real PG17 app + control clusters, real `AzGuard`, real `EnsureHandler` + `GuardedModuleLifecycle` + `mod_modules`, real `PackageStore`): signed package transitions `requested` → `enabled` with `ReadGrant::forRender()` returning `allowed: true`; `ConfiguredInstallation` fallback works; deactivated requester, revoked grant, and missing `subject_id` reject as `forbidden`; missing installation refuses to run; lost lease leaves request untouched.

### R-08 (done) Typed configuration for the extension package store (ea8dc1d3)
- **Files:** `config/flex-extensions.php`, `core/extensions/config/flex-extensions.php`, `core/extensions/src/PackageStoreOptions.php`, `core/extensions/src/PackageStore.php`, `core/extensions/src/ExtensionsServiceProvider.php`, `tests/Feature/Extensions/*`.
- **Done:** added `config/flex-extensions.php` (app + package) and readonly `PackageStoreOptions(storageRoot, ?catalogRoot, trustFile)` bound in `ExtensionsServiceProvider`; injected `PackageStoreOptions` + `$appBasePath` into `PackageStore` and removed all `getenv()` calls while keeping every path, symlink, and `0700` permission check. Updated isolated extension tests and `AssembledExtensionWorkerTest`, and refreshed offline dist locks via `lock-editions.php`.
- **Accept:** zero `getenv(` in `core/extensions/src`; `AssembledExtensionWorkerTest` proves cached config works with cleared `FLEXCMS_EXTENSION_*` env vars and enforces `0755`/inside-`base_path()`/missing-catalog rejections. Full `vendor-verify`, `qa` (Pint 2898, Rector, PHPStan L8 2578, deps 1603, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (244/244, 5,894 assertions), and `phpbench` passed.

### R-09 (done) The AzGuard audit table is never migrated (f47ce323)
- Solved together with R-27: `flex:schema` installs the table with the release schema.
- **Open:** `AssembledAppTestCase` still migrates vendor paths by hand. Let it install through the schema sets, so tests and installations use the same schema.

### R-10 (done) The first administrator receives no grants (ef9722dd)
- **File:** `core/identity/src/AzGuard/OwnerRole.php`, `core/identity/src/AzGuard/AdminOwnerGrant.php`, `core/identity/src/AzGuard/AdminAzGuardPanelProvider.php`, `core/identity/src/IdentityServiceProvider.php`, `packages/site/src/SiteServiceProvider.php`, `core/setup/src/RunInstall.php` (`Step::Role`).
- **Done:** declared `OwnerRole` (`#[Role('owner')]`, `#[SuperAdmin]`, resolving tagged `AssignmentScopeDefinition` scopes) on the AzGuard `admin` panel and added `AdminOwnerGrant::grantSiteOwner(StaffUser, string)`. `RunInstall` `Step::Role` grants the role idempotently on the created site and verifies `AccessChecker::allowed($staff, 'cms.document', 'write')`. Guarded by `AssembledAuthorizationTest` (idempotency, site scoping, deactivated owner denial) and `FullInstallerTest`.

### R-11 (done) Remove undeclared legacy permission fallbacks (4c20d2c5)
- **Files:** `core/extensions/src/Access.php`, `core/extensions/src/Filament/Purchases.php`, `packages/publication/src/Internal/PublicationAuthorizer.php`, `tests/Feature/Extensions/AssembledExtensionWorkerTest.php`, `tests/Feature/Publication/AssembledPublishReleaseTest.php`.
- **Done:** removed all `sit.node` fallback branches and redundant permission lookups so each check performs strictly one `AccessChecker::allowed()` call (`('ext.extension', 'extensions.<right>')` in `Access`/`Purchases` and `('cms.publication', '<right>')` in `PublicationAuthorizer`). Refreshed offline dist locks via `lock-editions.php`.
- **Accept:** zero `sit.node` references outside `audit/`, `docs/`, `plan/`; `AssembledExtensionWorkerTest` and `AssembledPublishReleaseTest` prove single-lookup behavior and real AzGuard allow/deny enforcement. Full `vendor-verify`, `qa` (Pint 2898, Rector, PHPStan L8 2578, deps 1603, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (246/246, 5,933 assertions), and `phpbench` passed.

### R-12 (done) `/admin` answers 500 in the assembled app (c452242e)
- **Files:** `core/identity/src/Panels/{AdminPackmanPanelProvider,StaffPanelAdmissionGate}.php`, `core/identity/src/AzGuard/{AdminAzGuardPanelProvider,ExecutionContextScopeResolver}.php`, `core/identity/src/IdentityServiceProvider.php`, `app/Providers/Filament/AdminPanelProvider.php`, `app/Composition/Compositions.php`, `core/panels/src/Clusters/{DeveloperCluster,SettingsCluster}.php`, `packages/publication/src/Filament/Clusters/PublicationCluster.php`, `packages/content/src/Models/Document.php`, `packages/site/src/Scopes/SiteMembership.php`, `core/setup/src/ProbeInstall.php`, `composer-dependency-analyser.php`.
- **Problem:** `PackmanFilamentPlugin::guardPanel('admin')` requires a Packman panel named `admin`, and none was registered. Every panel request threw `Filament panel "admin" references unknown guard panel "admin"`. The existing Filament tests never requested the panel over HTTP.
- **Done:** registered `AdminPackmanPanelProvider` (id `'admin'`, `StaffUser`, guard `'staff'`) via `PanelExtensionBridge::registerProviders()` and `StaffPanelAdmissionGate` (requires `mayAct()` and matching `flexcms.installation_id` when configured); added `ExecutionContextScopeResolver`, `Document` (`MapsAssignmentScope` + `ProvidesAssignmentScope` with `site()` relation), and `SiteMembership` (`FiltersAccessQueries`) for exact AzGuard visibility; added `AuthorizesPage` + `$azguardKey` to `DeveloperCluster`, `SettingsCluster`, `PublicationCluster`; registered `BladeHeroiconsServiceProvider` in `Compositions::uiProviders()` (and allowlisted `blade-ui-kit/blade-heroicons` in `composer-dependency-analyser.php`); declared the 12 resource `->abilities([...])` on `AzGuardPlugin::make()` while keeping `enforce(true)` on both plugins; removed unused `->databaseNotifications()` from `AdminPanelProvider`; activated `/admin/login` (200), `/admin` (302), and `foreign.invalid/admin/login` (404/421) probes in `ProbeInstall`.
- **Accept:** verified in `SiteRequestContextTest` (8/8) and `FullInstallerTest` (real `php-fpm` probing `/admin/login` 200, `/admin` 302, unknown host 421/404).

### R-13 (done) The shipped `agency` theme cannot be compiled (f003ae2d)
- **Done in 7f9a708a:** `flex:blocks:compile`, `BlockReleases`, `BlockSources`, `packages/render/config/flex-render.php`; the active release is bound as `BlockRegistry`.
- **Files:** `themes/{agency,showcase}/theme.json`, `examples/studio-pickup-demo/themes/*`, `packages/render/{config/flex-render.php,src/CompileBlocks.php,src/RenderServiceProvider.php,src/Exceptions/BlockReleaseUnavailableException.php,src/Release/{BlockReleases,BlockSources}.php}`, `packages/publication/src/PublicationServiceProvider.php`, `tools/release/build-editions.php`, `tests/Feature/Render/BlockReleaseCommandTest.php`, `tests/Feature/Setup/FullInstallerTest.php`, `bench/src/*`.
- **Done:** moved `studio.pickup-points` override and its `defaults` entries into `examples/studio-pickup-demo/themes/{agency,showcase}` (leaving only token palettes in shipped `themes/`); updated bench and `ContentTestCase` paths; pinned read-only `@themeply/css` defaults in `flex-render.php` and allowed `'agency'` profile in `CompileBlocks`; sorted `BlockSources` and made `BlockReleases` store relocatable sorted relative roots inside `active.php`; registered `flex:blocks:compile` as a Packman build command and wired `modules:compile` + `flex:blocks:compile` into `tools/release/build-editions.php` for both `cms` and `agency`; added `BlockReleaseUnavailableException::render()` returning `503 release_unavailable` (problem+json for API/content/MCP, HTML for public pages) and required `BlockRegistry` on `ReadPage::class` container binding.
- **Accept:** verified by `BlockReleaseCommandTest` (5/5, 89 assertions — default themes compile `r1`, published page renders with `/assets/r1/theme-agency-`, missing release answers `503 release_unavailable` on content/HTML/API while unknown host answers `421`), `FullInstallerTest` (uses pre-compiled release from `application.zip`), reproducible builds (`cms` & `agency` bit-for-bit identical via `compare-editions.php`), and `phpbench` (16/16).

### R-14 (done) The HTTP MCP endpoint has no way to authenticate (da6c9505)
- **Files:** `core/access/src/{Principal.php,Laravel/AgentPrincipalIdentity.php,Access/Internal/CoreXAccessContextMapper.php}`, `core/identity/{composer.json,database/migrations/2026_12_30_000120_create_agent_tokens.php,src/Tokens/*,src/Http/AgentBearerGuard.php,src/IdentityServiceProvider.php}`, `config/auth.php`, `packages/publication/src/Http/McpHttpController.php`, `tests/Arch/TableOwnershipArchTest.php`, `tests/Feature/Operations/AssembledOperationParityTest.php`, `tests/Feature/Tools/AssembledMcpHttpAuthTest.php`.
- **Done:** added `AgentPrincipalIdentity`, optional `AiAgent` abilities, and `CoreXAccessContextMapper` delegation to the delegating `staff_user` principal; added `idn_agent_tokens` table (SHA-256 `token_hash` only), `AgentTokenStore`, and stateless Octane-safe `AgentBearerGuard` registered as guard `'mcp'` (`agent_bearer`); switched `McpHttpController` strictly to `Auth::guard('mcp')->user()` and removed all `X-Agent-Client-Id` header trust and session fallback. Registered `'idn_' => 'core/identity'` in `TableOwnershipArchTest` and refreshed offline dist locks via `lock-editions.php`.
- **Accept:** verified by `AssembledMcpHttpAuthTest` (valid bearer token lists tools; unauthenticated and staff-session requests return 401; spoofed `X-Agent-Client-Id` cannot change audited `agent_client_id`; revoked/expired/wrong-installation/deactivated-staff tokens return 401; token abilities restrict operations; plaintext token never persisted) and updated `AssembledOperationParityTest`. Full `qa` (Pint 2904, Rector, PHPStan L8 2584, deps 1609, Blade 41/41, unit 403/403, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (250/250, 6,012 assertions), and `phpbench` passed.

### R-15 (done) OIDC: require token expiry and never cache a bad key set (84d7d9a9)
- **Files:** `core/tenancy/src/Authentication/Internal/Oidc/{IdTokenVerifier,JwksKeySet}.php`, `tests/Unit/Core/Tenancy/IdTokenVerifierAndJwksKeySetTest.php`.
- **Done:** required numeric `exp` claim and enforced matching `azp` whenever `aud` has multiple audiences or `azp` is present in `IdTokenVerifier`. Rewrote `JwksKeySet` so `fetch()` rejects non-array responses and `parseKeySet()` validates non-empty key sets BEFORE writing to cache (both on cache miss and during forced key-rotation refetch, and purging corrupted cached entries). Added optional `$tokenDecoder` / `$keySetParser` closures for unit testing without `firebase/php-jwt` in root `vendor/`. Refreshed offline dist locks via `lock-editions.php`.
- **Accept:** verified by `IdTokenVerifierAndJwksKeySetTest` (5/5, 19 assertions with Ed25519 signing via `ext-sodium`, covering missing/non-numeric `exp`, multi-audience without/wrong/valid `azp`, single-audience wrong `azp`, empty & malformed JWKS followed by valid JWKS login, and preserving valid cached keys across failed forced refetch). Full `qa` (Pint 2905, Rector, PHPStan L8 2585, deps 1610, Blade 41/41, unit 408/408, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (250/250, 6,012 assertions), and `phpbench` passed.

### R-16 (done) Make an approved batch executable once, and store only a token digest (134b4795)
- **Files:** `core/workflow/database/migrations/tenant/2026_12_30_000130_add_executed_status_to_sys_workflow_approvals.php`, `core/workflow/src/Approvals/{ApprovalBatchException,ApprovalBatchRepository,Console/ExpireApprovalBatchesCommand}.php`, `core/workflow/src/WorkflowServiceProvider.php`, `core/system/src/SystemServiceProvider.php`, `core/tools/src/Mcp/Laravel/ElicitationUrlIssuer.php`, `packages/publication/src/{Data/ApprovalConsumption,Data/PublishInput,PublicationManager,PublishRelease,PublicationServiceProvider,Http/ApprovalBatchController,Http/PublicationRoutes,Operations/RequestReleaseApprovalOperation,Operations/PublishReleaseToolOperation}.php`, `tests/Feature/Tools/{CmsMcpAndCliTest,McpAiSecurityTest,AssembledApprovalBatchExecutionTest}.php`.
- **Done:** added forward-compatible migration expanding `sys_workflow_approvals_ck` to allow `'executed'` plus partial unique index `sys_workflow_approvals_token_uq`; stored only `hash('sha256', $token)` in `elicitation_token` across both `ApprovalBatchRepository` and `ElicitationUrlIssuer` (never exposing stored digests on hydration); added atomic conditional `UPDATE ... RETURNING *` `ApprovalBatchRepository::consume()` moving `approved` -> `executed` inside `PublishRelease`'s transaction (bound to scope, `payload_hash`, and expiry); added `flex:approvals:expire` command scheduled every 5 minutes and allowlisted in `SystemServiceProvider`'s write barrier; wired `POST /admin/approvals/{batchId}/execute` and `PublishReleaseToolOperation::executeApproved()` while keeping `AiAgentPolicyGuard` strict for `PrincipalKind::AiAgent`. Refreshed offline dist locks via `lock-editions.php`.
- **Accept:** verified by `CmsMcpAndCliTest`, `McpAiSecurityTest`, and `AssembledApprovalBatchExecutionTest` (real PG17 assembled app, zero container doubles: digest-only DB storage, AI agent still blocked 403 `ai_action_forbidden` even with `approvalBatchId`, single-use `approved` -> `executed` release publish, 409 replay, 409 changed theme/hash/revision, 410 expiry after approval, 404 wrong site, scheduled `flex:approvals:expire --json`), `vendor-verify`, full `qa` (Pint 2909, Rector, PHPStan L8 2589, deps 1614, Blade 41/41, unit 408/408, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (251/251, 6,103 assertions), and `phpbench`.

### R-17 (P2) Remove or connect `LocaleContext`
- **Files:** `core/intl/src` (`LocaleContext`, `IntlServiceProvider`).
- **Problem:** it is a singleton fixed to `en`, has no consumer and ignores `ExecutionContext::$locale`.
- **Target:** delete it and its binding; formatters take the locale from `ExecutionContext`.
- **Accept:** no reference remains; `composer analyse` and `composer test:arch` pass.

### R-18 (P1) Verify a block release when it is activated, not on every request
- **Files:** `packages/render/src/Data/BlockRegistry.php`, `packages/render/src/Release/BlockReleases.php`, `packages/publication/src/Cache/PersistentReleaseStore.php`, `packages/render/src/RenderPage.php`.
- **Problem:** under PHP-FPM each request that needs the registry hashes every template source, compiled view and public asset, and `RenderPage` hashes the compiled views again.
- **Target:** `flex:blocks:compile` verifies fully; the runtime loads the OPcache-backed file and checks only its checksum; `flex:doctor` runs the full verification.
- **Edge cases:** retained older releases, a release edited on disk, preview mode.
- **Accept:** a public request reads no file outside the views it renders; tampering is still reported by `flex:doctor`.
- **Verify:** `vendor/bin/phpunit tests/Unit/Render tests/Feature/Render`

### R-19 (P1) Permission checks must not skip themselves
- **Files:** `packages/content/src/Editing/SaveDraft.php` and `SealRevision.php` (`assertAuthorized`), `packages/content/src/Internal/ContentAuthorizer.php`, `packages/seo/src/Operations/UpdateSeoMetaOperation.php`, `packages/chat/src/ChatManager.php`.
- **Problem:** the check is skipped when no `AccessChecker` is given, and in `SaveDraft`, `SealRevision` and `ChatManager` also when the principal is null.
- **Target:** `AccessChecker` and `Principal` are required parameters. Internal callers without a user pass an explicit system principal.
- **Edge cases:** bundle import, scheduled publication, chat threads opened by the system.
- **Accept:** calling any of these without a principal is a type error; no `instanceof AccessChecker` remains in an authorization path.
- **Verify:** `composer analyse && composer test:unit`

### R-20 (P1) Bundle import: atomic, restartable, bounded
- **Files:** `packages/bundle/src/SiteBundle/SiteBundleImporter.php`, `SiteBundleExporter.php`.
- **Problem:** sections are committed one by one and new ids are drawn on each run, so a failed import leaves a half-filled site and a retry collides with it. All media blobs are held in memory, with no limit on their unpacked size.
- **Target:** persist the id map with the job and skip finished sections on restart; stream blobs through a temporary file; refuse an archive whose declared sizes exceed a configured limit before reading it.
- **Accept:** a process killed after `documents` completes on retry without duplicates; an oversized archive is refused before any write.
- **Verify:** `vendor/bin/phpunit --filter Bundle`

### R-21 (P1) `StageOne` can hang on a verbose child process
- **File:** `bootstrapper/src/StageOne.php`.
- **Problem:** it reads all of stdout before stderr. A child that writes more than one pipe buffer to stderr blocks, and the installer waits forever holding the release lock.
- **Target:** read both pipes with `stream_select`, cap the captured size and add an overall deadline that terminates the child.
- **Accept:** a child writing 1 MiB to stderr finishes; a sleeping child ends with `stage1_timeout`.
- **Verify:** `vendor/bin/phpunit --filter StageOne`

### R-22 (P1) Framework caches are shared between releases
- **File:** `core/setup/src/Host.php` (`application()`).
- **Problem:** the services, packages and config caches live in shared storage, so a new release can start with the previous release's package manifest and cached config. Cache and queue are also fixed to `array` and `sync`.
- **Target:** put the caches in a directory named after the release id; read cache and queue drivers from the host document, with today's values as defaults.
- **Accept:** after switching releases, a provider added by the new release is loaded.

### R-23 (P2) One setting for topology and one for the app id
- **Files:** `config/runtime.php`, `config/topology.php`, `config/flexcms.php`.
- **Problem:** `FLEX_TOPOLOGY` feeds `runtime.topology` and `topology.mode`; `runtime.app_id` (`site`) and `flexcms.app_id` name different things alike.
- **Target:** keep `runtime.topology` and `flexcms.app_id`; `config/topology.php` keeps only routes and profiles.
- **Accept:** one reader per setting; `composer analyse` passes.

### R-24 (done) Deliver form notifications and webhooks through the outbox (442348cf)
- **Done:** removed synchronous post-commit notification/webhook dispatch from `SubmitFormOperation`, simplified `SubmissionResult` (`outboxEventId`), and wrote a single non-PII `forms.submission.received` v1 outbox event inside the submission transaction (`ClassicOutboxDriver`). Added `DeliverFormSubmissionConsumer` (declared in `FormsModule::events()`, wired in `FormsServiceProvider`) which skips gracefully when `NotificationCenter`/webhook bindings are absent, preserves strict SSRF checks (`WebhookDestination::fromUrl()` + public-IP resolution), and delivers `NotificationCenter::notify()` inside `WorkAuthentication` + `TenantContextResolver::current()` + `DataScopeFactory` + `WorkScopeRunner` using the recipient's active `StaffUser` via `StaffPrincipalLookup`.
- **Accept:** verified by `FormIdempotencyAndRetentionTest` (single outbox row in transaction, replay writes 0 extra rows, absent `NotificationCenter` skips cleanly, HMAC signature verified), `SecurityHardeningRegressionTest` (queues `forms.submission.received`, loopback URL throws `InvalidArgumentException('webhook_url_forbidden')`), and `AssembledOutboxDeliveryTest::test_form_submission_delivers_notification_via_outbox_once_across_replay` (real PG17 assembled app).

### R-25 (P2) One rendering path and no service location in publication
- **Files:** `packages/publication/src` (`ResolvePage`, `ReadPublishedPage`, `ReleaseStore`), `packages/content/src/Filament` pages.
- **Problem:** `ResolvePage` has a second path that loads revisions directly when the registry is missing and returns unrendered blocks. Dependencies are nullable and fetched with `app()`.
- **Target:** require the dependencies in constructors and delete the second path. `app()` stays only where Filament creates the object.
- **Accept:** no `function_exists('app')` in `packages/publication/src` or `packages/render/src`; without a block release the answer is 503.
- **Verify:** `composer analyse && composer test:unit`

### R-26 (P2) Let packages declare their Octane state
- **File:** `config/octane.php`.
- **Problem:** the `flush` list names package classes by hand, so a new stateful service is easily forgotten.
- **Target:** each provider registers its stateful services with the existing worker state registry; the config lists only that registry.
- **Verify:** `composer test:octane`

### R-27 (done) Central module schema sets cannot be installed (f47ce323)
- **Confirmed:** AzGuard writes its audit row in the same transaction as the grant, so on an installed release every grant failed with `relation "azg_audit_log" does not exist`.
- **Cause:** module migrations record their tables in `mod_records`, which the tenant scope creates, and the central scope runs first.
- **Done:** `TenantModuleSchemaSets` installs module sets that packages declare as central in the tenant scope; the scope order is unchanged. `config/azguard.php` keeps grants and their audit log in one scope.
- **Verified:** `ReleaseProfileTest` installs every registered set, grants a permission and finds its audit row.
- **Limit:** FlexCMS installs both scopes into one database. If they are ever split, the chat add-on tables would be separated from the Chatom core tables; that needs `mod_records` in the central scope, upstream in Packman.

### R-28 (done) Build the release profile in the release pipeline (30588470)
- **Affected:** `tools/release/build-editions.php`, `.github/workflows/ci.yml`, `Makefile`, `composer-dependency-analyser.php`, `tests/Feature/Setup/FullInstallerTest.php`, `config/platform/{origins.json,repository.sha256}`.
- **Done:** updated `BuildEditions` to run `flex:release:profile` on two fresh temporary PostgreSQL 17 databases (dropped in `finally` with `WITH (FORCE)`), ship `bootstrap/{plan,registry,schema-map}.json` inside `application.zip` and alongside the release output, and removed manual `plan.json` construction plus unused `providers.json`/`writers.json` reads. Added `pg-app`/`pg-control` services to CI `reproducible-release` job and `$(COMPOSE) up -d --wait` to `Makefile` `release-check`. Deleted `config/platform/schema-map.json`, `core/setup/src/ReleaseFiles.php`, and 20 dead Wave 1/2 release scripts/helpers (`CompileProfile.php`, `InspectBoot.php`, `ReadWorkspace.php`, `preflight.php`, `prepare.php`, `current.php`, `probe.php`, `verify.php`, `sign-test.php`, `artifact.py`, `boot.sh`, `build-current.sh`, `build-pair.sh`, `check.sh`, `test.sh`, `phpunit.xml`, `Support/*`, `tests/ProfileCompositionTest.php`). Updated `composer-dependency-analyser.php` to remove deleted script ignores and empty `tools/release/tests` and document `symfony/yaml` retention for offline `editions/agency/composer.lock` generation. Refreshed offline dist locks via `lock-editions.php`.
- **Accept:** verified by `FullInstallerTest` + `ReleaseProfileTest` (3/3, 120 assertions: `config/platform/schema-map.json` absent; `cms` and `agency` ship matching `plan.json`/`registry.json`/`schema-map.json`; unpacked `agency` archive installs & compares `matches: true` via `flex:schema` without `--map`; unpacked `cms` archive installs via `StageOne::start()` to `ready: true`), bit-for-bit deterministic pair build (`cms` 18,098 files `65403e53...`, `agency` 18,123 files `a21b1b11...`), `vendor-verify`, full `qa` (Pint 2895, Rector, PHPStan L8 2577, deps 1602, Blade 41/41, unit 402/402, arch 69/69, octane 14/14, templates 3/3, `ci-pins`), `pg` (241/241, 5,849 assertions), and `phpbench`.

### R-29 (done) Prove the whole installer on an assembled release (ef9722dd)
- **Affected:** `bootstrapper`, `core/setup`, `core/identity`, `core/system`, `core/foundation`, `packages/{site,render,publication}`, `editions/*`, `tools/release/*`, `public/index.php`, `artisan`.
- **Done:** verified end-to-end by `tests/Feature/Setup/FullInstallerTest.php` — builds `editions/cms` offline, unpacks `application.zip`, runs `flex:release:profile`, `flex:blocks:compile`, and `modules:compile`, signs Ed25519 trust envelopes, executes isolated `StageOne::start()` against two empty PG17 DBs with a non-DDL `site_runtime` role, runs real `php-fpm` probes (`/`, `/api/v1/page?path=%2F`, `/install`, `foreign.invalid`), and asserts `ready: true`, `sys_installations`, `users.installation_id`, 1 `owner` grant, `site_sites.account_id`, and `pub_release_heads.release_no = 1`.
- **Built-edition & runtime bugs fixed on the way:** added `'identity'` to `BuildEditions::CORE_MODULE_PACKAGES`; added `App\` PSR-4 autoload to `editions/{cms,agency,platform-core}/composer.json`; updated `LocalAutoload` for `App\Composition\` and multi-dir PSR-4 (`Flex\Blocks\`); added local `core/*`/`packages/*` discovery & root resolution in `ModuleDiscoverer` and `SetupSchemaCommand`; dropped stale `flexcms/runtime:tenant` prerequisite from `SiteSchemaSets`; wired `IndependentControlStore` as `ControlStoreIsolation` and set `corex.scope.*`, `flexcms.topology_path`, `flexcms.release.write_barrier_file` in `Host`; created `StaffWorkPrincipal` for durable work resumption in non-tenancy editions; fixed `RunStep` stage `'started'` → `'running'` (`stp_steps_ck_ck`); handled `ExecutionContext` in `SiteContext::siteIdOf()`; passed explicit public read policy in `ReadPage::__invoke()` (keeping `ReadPage::handle()` default-deny); passed `canonicalDomain` in `PublishHome`; updated `ProbeInstall` to check `r<N>` generation label and defer `/admin/login` probes until R-12.
- **Note:** `/admin/login`, `/admin`, and `foreign.invalid/admin/login` HTTP probes inside `ProbeInstall` are now active as of R-12 (`c452242e`).

### R-30 (P2) Remove all legacy `corex` naming with zero compatibility shims
- **Affected:** 284 files / 557 lines across `core/`, `packages/`, `app/`, `config/`, `tools/`, `tests/`, including 18 `corex-*.php` config files (`config/corex-{operations,access,context}.php`, `core/*/config/corex-*.php`).
- **Problem:** `corex` was an earlier standalone package that is now inside FlexCMS under the `Flex\` namespace. Legacy `corex-*` configs, `corex:*` commands, `COREX_*` env vars, `CoreX*` class names, and docblock/test references remain.
- **Target:** rename every remaining `corex-*` config, `corex:*` command, `COREX_*` env var, `CoreX*` class, and comment/test reference to `flex-*` / `flex:*` / `FLEX_*` / `Flex*` with zero compatibility aliases or fallbacks.
- **Accept:** zero `corex` occurrences remain in source, config, or tests, enforced by an arch test in `tests/Arch/`.

## Architectural Proposals (Needs Decision)

### A-01 (done) How a deployment learns its installation id (c50eb458)
- **Done in 9bed4fb3:** typed `ConfiguredInstallation` from `config/flexcms.php`; `TrustHostsMiddleware` attached to every content, publication and forms route, protected media and the panel; one active context (`ContextStateHolder`, mirrored to the container); tenant is the site's account; queued jobs no longer inherit the previous job's site.
- **Done in c50eb458:** Option (b) implemented — added `Host::discoverPrivateDir()`, `Host::fromPrivateDir()`, `Host::readRestoreEpoch()`, and `Host::syncRestoreEpoch()` (`$private/restore-epoch`, mode `0600`); routed both `public/index.php` (keeping `/_environment` strictly gated on `FLEXCMS_CLOSED_POOL`) and `artisan` through `Host::fromPrivateDir()`; aligned `RunInstall` `ExecutionContext::$restoreEpoch` with `$plan->binding->restoreEpoch` and persisted `$private/restore-epoch`; synced `FLEXCMS_RESTORE_EPOCH` + `$private/restore-epoch` after `RotateRestoreEpoch::apply()`; rejected stale-epoch queued contexts in `Context::hydrated()` via `ExecutionContextRunner::hydrate()`.
- **Accept:** verified by `SiteRequestContextTest` (9/9, stale-epoch `Context::hydrate()` throws `StaleEpochJobException`) and `FullInstallerTest` (clean subprocess boots `Host::fromPrivateDir()` without `FLEXCMS_CLOSED_POOL`/env identity -> `/` 200, `/admin/login` 200, `foreign.invalid` 421, `/_environment` 404; `artisan flex:extensions:run --once` exits 0 `idle`; `RotateRestoreEpoch` syncs `restore-epoch` file/env and fresh boot rejects stale queued context).

### A-02 (P1) Reduce `core/sdk` to contracts that have a consumer
- **Affected:** `core/sdk`, any external module built on it.
- **Facts:** no consumer in `core/`, `packages/` or `app/` for `CascadeEvaluator`, `CrmSettingsHierarchy`, `ModuleSettingsContributor`, `SettingOverrideLayer`, `Entity*`, `PermissionCatalogContributor`, `RolePresetGrant`, `Expose{Rest,Wire,Mcp}`, `MoneyString`, `DateRangeValue`, `RetentionProfile` and others. `SettingsScopeLevel` (7 CRM levels), `CmsSettingsHierarchy` and `CrmSettingsHierarchy` describe the same idea in two incompatible ways.
- **Trade-off:** removal is breaking for out-of-tree users that cannot be seen from this repository.
- **Recommended:** confirm external use, then move CRM-only types to the CRM product and keep the string-based `SettingsScopeHierarchy` as the single model.

### A-03 (P1) Enforce the validity window of trust roots
- **Affected:** `core/trust` (`TrustRoots`, `EnvelopeVerifier`), `bootstrapper`, release tooling.
- **Facts:** `validFrom` and `validUntil` are parsed and stored, but nothing checks them after rotation, so an expired root keeps verifying.
- **Trade-off:** strict enforcement can lock out an offline installation that missed a rotation.
- **Recommended:** refuse new releases and receipts signed under an expired root; keep verifying artifacts already installed; report it in `flex:doctor` 30 days ahead.

### A-04 (done) Host profile for installation and schema changes (dc968761)
- **Decision:** signed release profile. The signed release manifest already pins `bootstrap/plan.json` (`packageSetDigest`), so that file is the profile; there is no second signature.
- **Done:** `flex:release:profile {release}` records the schema on two empty databases and writes `plan.json`, `registry.json` and `schema-map.json`. `ReleaseProfile` checks the file against `PROFILE_PLAN_SHA256`; production refuses a profile without that digest.
- **Verified:** build, then `apply` and `compare` on two other empty databases report `matches: true` (`tests/Feature/Setup/ReleaseProfileTest.php`).
- **Follow-ups:** R-28, R-29.

### A-05 (done) Decide which platform packages the default CMS composition contains (a54f88e0)
- **Done:** `scheduler`, `notifications`, and `workflow` are registered in `Edition::Cms` and `Edition::Agency` (and added to `editions/{cms,agency}/{composer.json,edition.json}`). `ScheduledReleasePlanner` binds in `PublicationServiceProvider::boot()` only when `WakeupScheduler` is bound. `flex:doctor` (text and `--json`) reads `flexcms.optional_features` and lists every switched-off optional capability (`chat`, `custom-fields`, `import-export`, `intl`, `search`, `tenancy`, `webhooks` in default `cms`).
- **Verified:** `EditionCompositionBindingsTest::test_doctor_reports_disabled_optional_features_on_cms_edition` and `test_scheduled_release_planner_is_absent_without_scheduler_provider`.
