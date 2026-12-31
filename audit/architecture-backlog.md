# Architecture Backlog

Priorities: `P0` broken or unsafe in production, `P1` structural, `P2` hygiene. Mark finished items `DONE <sha>`.

Standard verification (`QA`): `composer analyse && composer lint:check && composer refactor:check && composer deps && composer test:unit && composer test:arch`

## Ready for Implementation (Routine / Localized)

### R-01 (P1) Settings DTOs overwrite each other per module
- **Files:** `core/panels/src/Registries/SettingsFormRegistry.php` (`registerDto`), `PanelContributionRegistry.php` (feeds `settingsDtoClasses`).
- **Problem:** `registerDto` is keyed by module id, so only the last class of `settingsDtoClasses` survives.
- **Target:** key by `(moduleId, dtoClass)`; reads by module id return a list; registering the same pair again is a no-op (Octane replay).
- **Accept:** a module declaring two DTOs renders both sections; replaying the contribution leaves the count unchanged.
- **Verify:** `vendor/bin/phpunit tests/Unit/Core/Panels` and QA.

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

### R-07 (P0) The extension worker rejects every request
- **Files:** `core/extensions/src/Console/RunRequests.php`, `ApplyPackage.php`, `ExtensionsServiceProvider.php`.
- **Problem:** `RunRequests` calls `ApplyPackage::handle($claim)` without an actor or a context, so `Access::write()` throws `forbidden` and the request is marked `rejected`. `ApplyPackage::$handler` is nullable and unbound, so it is always `null`; the declarative block module is never enabled and `ReadGrant` then hides the block.
- **Target:** act for the person who asked: `Principal::staff($claim->subject_id)`; refuse a claim without `subject_id`. Run each claim inside `ExecutionContextRunner::run()` with an `ExecutionContext` built from the claim (`installation_id`, `site_id`, `restore_epoch`). Make `EnsureHandler` a required dependency. Make `--installation` and `--epoch` required, or read both from the installation identity (A-01).
- **Edge cases:** requester deactivated or grant removed between request and apply gives `rejected/forbidden`; a lost lease must not write.
- **Accept:** a feature test with the real `AccessChecker` (see `AssembledAuthorizationTest`) takes a signed package from `requested` to `enabled` through the command, and `ReadGrant::forRender()` then returns `allowed: true`.

### R-08 (P1) Typed configuration for the extension package store
- **File:** `core/extensions/src/PackageStore.php` (`getenv` for `FLEXCMS_EXTENSION_STORAGE`, `_CATALOG`, `_TRUST`).
- **Target:** add `config/flex-extensions.php` and a readonly `PackageStoreOptions(storageRoot, ?catalogRoot, trustFile)` bound in the provider. Keep every path and permission check.
- **Accept:** no `getenv` in `core/extensions/src`; works with cached config.

### R-09 (P0) The AzGuard audit table is never migrated
- **Files:** `core/identity/src/IdentitySchemaSets.php` or the edition schema map; `AdminAzGuardPanelProvider` installs `AuditPlugin`.
- **Problem:** `php artisan migrate` does not create `azg_audit_log`, and with `AuditPlugin` every role or permission grant fails with `42P01`.
- **Target:** register `azguard-audit/database/migrations` as a schema set owned by identity.
- **Accept:** granting a permission works on a freshly migrated database without `vendor:publish`; remove the explicit audit path from `AssembledAuthorizationTest`.

### R-10 (P0) The first administrator receives no grants
- **File:** `core/setup/src/RunInstall.php`, `Step::Role` (it only checks `canAccessPanel` and reports `site.read`, `site.manage`).
- **Target:** grant the installer's administrator an owner role on the created site through `AzGuard::panel('admin')->for($staff)->grantRole(..., on: site)`, idempotently. Declare the role in `AdminAzGuardPanelProvider` with every catalog permission.
- **Accept:** after installation the administrator can create a page; running the step again adds no second grant. Until then use `azguard:permissions:grant`.

### R-11 (P1) Remove undeclared legacy permission fallbacks
- **Files:** `core/extensions/src/Access.php`, `Filament/Purchases.php`, `packages/publication/src/Internal/PublicationAuthorizer.php`.
- **Problem:** they fall back to entity `sit.node`, which no module declares, so it can never allow.
- **Target:** one lookup per check; delete the `sit.node` branches.
- **Verify:** `vendor/bin/phpunit tests/Feature/Extensions tests/Feature/Publication` and QA.

## Architectural Proposals (Needs Decision)

### A-01 (P0) One request identity and context for HTTP, admin and workers
- **Affected:** `packages/site`, `core/foundation`, `core/access`, `core/identity`, `core/setup`, `packages/{content,forms,media,chat,seo}`, `app/`, `config/`.
- **Facts:**
  1. `TrustHostsMiddleware` is only an alias. No route or panel attaches it, so public routes and `/admin` never receive an `ExecutionContext`.
  2. It reads `flexcms.installation_id`, `flexcms.app_id` and `flexcms.restore_epoch`, which no config file defines.
  3. It binds the context in the container, but `CoreXAccessContextMapper` reads `ContextStateHolder`, which only `ExecutionContextRunner` fills.
- **Consequence:** scoped admin tables are empty (they fail closed since 3ca971b3; before, they listed every site's rows).
- **Options:** (a) attach the middleware to routes and the panel, with a typed installation identity read from config written by the installer; (b) read the identity from `sys_installations` per request, which adds a query to the hot path.
- **Recommended:** (a). Add `config/flexcms.php` and a readonly `InstallationIdentity`; enter the context only through `ExecutionContextRunner`, which also binds the container instance; attach to the CMS route group and to the panel as persistent middleware so Livewire updates carry it.
- **Decision needed:** where the installer persists the identity, and how requests behave before installation (a wrong host answers 421, which would include the login page).

### A-02 (P1) Reduce `core/sdk` to contracts that have a consumer
- **Affected:** `core/sdk`, any external module built on it.
- **Facts:** no consumer in `core/`, `packages/` or `app/` for `CascadeEvaluator`, `CrmSettingsHierarchy`, `ModuleSettingsContributor`, `SettingOverrideLayer`, `Entity*`, `PermissionCatalogContributor`, `RolePresetGrant`, `Expose{Rest,Wire,Mcp}`, `MoneyString`, `DateRangeValue`, `RetentionProfile` and others. `SettingsScopeLevel` (7 CRM levels), `CmsSettingsHierarchy` and `CrmSettingsHierarchy` describe the same idea in two incompatible ways.
- **Trade-off:** removal is breaking for out-of-tree users that cannot be seen from this repository.
- **Recommended:** confirm external use, then move CRM-only types to the CRM product and keep the string-based `SettingsScopeHierarchy` as the single model.
