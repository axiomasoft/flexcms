# FlexCMS Refactoring Audit & Target Modular Blueprint

**Date:** 2026-12-26
**Baseline:** `main@1e8583d` (post-Wave 2 merge `264ea31`)
**Branch:** `refactor/v2-core-ecosystem-filament-ci`

## 1. Executive Summary

FlexCMS was designed in `plan/` (26 deep-research prompts, 52 decisions, 8 ADRs) as a Bitrix-style modular Laravel 13 CMS with an optional FlexStore commerce module, built on top of the Axioma Soft ecosystem (`packman`, `corex`, `azguard`, `vaulter`, `commerz`, `chatom`, `themeon`).

Waves 1 (`T01`–`T19`) and 2 (`T20`–`T46`) built strong **supply-chain, Ed25519 trust, schema-determinism, and multi-cluster PG17 recovery primitives**, **but fell short of clean modular architecture, real Filament 5 UX, latest ecosystem alignment, performance, and CI discipline**:

| Area | Current State (`main@1e8583d`) | Target State |
|---|---|---|
| **Packaging & Autoloading** | 0 `composer.json` files in root, `installer/`, or 10 `packages/*`. 16 handcrafted `autoload.php` hacks + `ReflectionClass` + `require_once` in `SitePanel`. | Root monorepo `composer.json` + per-package PSR-4 `composer.json` manifests; zero manual `autoload.php` hacks. |
| **Axioma Soft Versions** | `azguard@e2de6ada` (missing #138 refactor/security/perf), `vaulter@2a8709c7` (68 commits behind), `commerz@f29f9fde` (unmerged branch + stale `packagePins`), `chatom`/`tenant`/`themeon` behind `main`. | All repos pinned to latest `main` (`20261226`), **free MIT `vaulter-core`/`vaulter-media` only**, `azguard-filament` added, Commerz P6 from `main`, optional `flexcms/chat` (`axiomasoft/chatom`). PHP `>=8.5 <8.7`. |
| **FlexCMS ↔ FlexStore & Studio Isolation** | Hardcoded `FlexStore\Storefront`, `Commerz`, and `Studio\Pickup` imports/branches across `sites`, `content`, `publication`, `render`, `delivery`, and `app/Bridge`. `StorefrontServiceProvider` calls `assertProfile('store')`. | True Bitrix-style optional modules via extension registries (`ModulePermissionContributor`, `BlockDataSourceRegistry`, `BlockPreviewRegistry`, `BlockSnapshotRegistry`, `BlockApiProjectorRegistry`, `ReservedSubtreeRegistry`, `InstallStepContributor`, `HealthProbeContributor`). Zero leakage into CMS core. |
| **Encapsulation & DB Ownership** | 35+ cross-package `\Internal\` imports (including `Extensions\PublicationHead extends Publication\Internal\GenerationRows`). 49+ direct foreign-table SQL calls. Copy-pasted 5-table `aut_*`/`sit_*` auth locking across 5+ packages. 585 `app()`/`resolve()` calls. | Narrow public contracts (`SiteAccessGuard`, `DocumentRepository`, `GenerationRepository`, `MediaGrantRepository`, `ExtensionGrantRepository`, `SiteDirectory`, `InstallationMarkerReader`), CoreX `AuditLogger`, typed `SiteDataContext`. Enforced by AST arch tests. |
| **Admin UI (Filament 5)** | All 10 Filament 5 providers booted, **0 Filament Resources/Pages/Widgets/Tables/Forms/Actions**. Raw Laravel closures rendering 9 unstyled standalone HTML documents + 2,140-LOC raw Livewire `EditPage`. No logout, JSON 403 on bad login. | Real modular Filament 5 `AdminPanelProvider` (`PackmanFilamentPlugin` + `AzGuardPlugin` + `AdminPanelPluginRegistry`), native login/logout, real Filament Pages/Tables/Forms/Actions/Widgets across Content, Publication, Media, Sites, Forms, Extensions, Storefront (optional), and Chat (optional). |
| **Code Decomposition** | 47 files >300 LOC. Monoliths: `EditPage.php` (2,140), `CompileBlocks.php` (1,927), `PageDraftMapper.php` (1,502), `PlanSchema.php` (1,088), `CompileRoutes.php` (1,065), `ApplySchema.php` (1,008), `Setup.php` (986), `ResolvePage.php` (970). | Focused single-responsibility collaborators; `EditPage` <350 LOC; no `require_once $tmpFile` in `ProposalImporter`; test hooks removed from public Livewire signatures. |
| **Performance & Caching** | `InMemoryPageCache` & in-memory `ReleaseStore` only (cold every FPM request). Full GD raster decode on every public `GET /media/{grant}/v{n}`. Always `private, no-store`. N+1 in `OrderListPage`, `ManageCatalog`, and `edit-page.blade.php`. | Persistent Laravel `PageCache` & `ReleaseStore`. Verify GD/EXIF once at `PrepareGrant` + `StreamedResponse` on GET. Safe `ETag`/`304` on static pages (fail-closed `no-store` for dynamic/revocable blocks). Batched queries & O(1) query budgets. |
| **Security & Prod Readiness** | Missing `->middleware('web')` on 2 `ContentRoutes` endpoints. Unsafe JS interpolation `'{{ ... }}'` in Livewire attrs. Hardcoded `.test`/`.localhost` 404 in `PublicationPanel` and `.test` email ban in `ReceiveSubmission`. `current.php` requires `tests/Support/Publisher/PublisherKeyring.php`. | Consistent `web` middleware, `@js(...)` escaping, proper Blade theme layout (`<meta viewport>`, localized `aria-label`, semantic `Link`/`Group` blocks), configurable host/email/sandbox policies, explicit signing key injection. |
| **Testing & CI** | 0 unit tests, 28 orphaned tests (all 27 Wave 2 tests + `PublishedPageJourneyTest` missing from `phpunit.xml`), `ext-gd` missing from `Dockerfile`, no `.github/`, no PHPStan/Pint/Rector/Deptrac/PHPBench. | `ext-gd` in `Dockerfile`, `docker-compose.test.yml`, unified `phpunit.xml` (0 orphans), fast pure Unit suite, Arch fitness tests, Blade/Theme validator, Filament Livewire tests, PHPStan Level 8+ strict, Pint & Rector (migrations excluded!), PHPBench + query budgets, SHA-pinned multi-stage GitHub Actions CI. |

## 2. Detailed Plan vs Implementation Findings

### 2.1 Dependency Graph & Encapsulation Violations
1. **Forbidden `Extensions -> Publication` edge** (explicitly rejected in `plan/product-launch/synthesis/integration-checks.md`):
   - `packages/extensions/src/DisablePackage.php` imports `App\Publication\HideExtension` and `FlexCMS\Publication\Data\FallbackRequest`.
   - `packages/extensions/src/Filament/Purchases.php` imports `FlexCMS\Publication\Internal\GenerationRows`.
   - `packages/extensions/src/PublicationHead.php` extends `FlexCMS\Publication\Internal\GenerationRows`.
2. **CMS Core hard-wired to Demo Package (`Studio\Pickup`)**:
   - `packages/content`, `packages/publication`, `packages/delivery`, `app/Bridge/Boot/CurrentHost.php`, `app/Publication/PanelChanges.php`, and `packages/render/autoload.php` directly import `Studio\Pickup\*` or hardcode `'studio.pickup-points'`.
3. **CMS Core hard-wired to FlexStore (`FlexStore\Storefront` / `Commerz`)**:
   - `packages/sites/src/ResolveSite.php` imports `App\Bridge\Boot\StorefrontServiceProvider`; `SiteScope::$channel` and `SitesModule::RIGHTS` hardcode commerce fields/rights (`orders`, `catalog`).
   - `packages/content/src/Preview/IssuePreview.php`, `packages/publication/src/Queries/ResolvePage.php`, `packages/publication/src/Http/V1/PageMapper.php`, and `app/Publication/PanelChanges.php` hardcode `'store.offer-grid'` and `'/shop'`.
   - `packages/delivery/src/Installation/StorefrontStep.php` directly imports `FlexStore\Storefront\*`; `PlanSchema.php` hardcodes `CommerzMigration`; `DeploymentHealth.php` reads `app('store.receiver.lag')`; `CompileBlocks.php` hardcodes `/^(?:Commerz|FlexStore\\Storefront)\\/`.
4. **Upward `packages/* -> App\*` imports**:
   - `sites`, `content`, `extensions`, `forms`, `storefront`, and `delivery` all reference `App\Bridge\*` or `App\Publication\*`.
5. **Cross-Owner SQL & Vendor `\Internal\` Imports**:
   - `packages/publication/src/Publish.php` inserts directly into `sys_audit_log` (CoreX `AuditLogger` unused).
   - `packages/publication/src/PublicationServiceProvider.php` imports `CoreX\Messaging\Internal\ArrayMessageContractRegistry`.
   - `packages/sites`, `packages/content`, `packages/publication`, `packages/media-publication`, and `packages/extensions` duplicate raw SQL locking across `sit_sites`, `sit_users`, `aut_role_assignments`, `aut_role_matrix`, and `aut_direct_grants`.
   - `packages/delivery/src/Recovery/` directly mutates `mga_grants`, `mga_sources`, `ext_site_grants`, and `ext_requests`.
   - `packages/forms/src/ReceiveSubmission.php` and `packages/storefront/src/Access/GuestPrincipal.php` temporarily swap `WorkPrincipalAuthority::class` in the container with synthetic service principals.

### 2.2 Deferred / Incomplete Wave 2 Items Observed
- 0 of 7 real human editors observed (`humanParticipants: 0`).
- No VPS physical PITR measurement (T45 ran locally on Docker PG17).
- Dual page storage (`sit_nodes` legacy prototype alongside `cms_nodes`) remained active in `panel.blade.php`, `MediaPublication`, and `Storefront`.
- `packages/forms` had zero tests in root `phpunit.xml`.
- `tools/release/build-pair.sh` contained a hardcoded git-diff freeze against historical commit `a1d9e7c8` (T25).
- `tools/release/Dockerfile` lacked `ext-gd` while `build-current.sh` referenced an unversioned `flexcms-t01:p1-gd` image.

## 3. Target Modular Architecture

```mermaid
flowchart TB
  HOST["Laravel 13 Host · AdminPanelProvider (Filament 5 + Packman + AzGuard)"]
  subgraph CMS["FlexCMS Core (zero commerce / chat / demo imports)"]
    SITES["flexcms/sites · SiteScope, SiteAccessGuard, SiteDirectory, Plugin/Capability Registries"]
    RENDER["flexcms/render · Block Compiler, Theme Layering, BlockDataSourceRegistry"]
    CONTENT["flexcms/content · Documents, Drafts, Decomposed Editor, ContentFilamentPlugin"]
    MEDIA["flexcms/media-publication · Vaulter Derivatives, StreamedResponse, MediaFilamentPlugin"]
    PUB["flexcms/publication · Atomic Generation Head, LaravelPageCache, Blade Layout, PublicationFilamentPlugin"]
    FORMS["flexcms/forms · Contact Block, Inbox, FormsFilamentPlugin"]
    EXT["flexcms/extensions · Declarative Grants, Worker, ExtensionsFilamentPlugin"]
    DLV["flexcms/delivery · SchemaRunner, Trust, Install/Health Contributor Contracts"]
  end
  subgraph OPT["Optional Modules (installed on top of FlexCMS)"]
    STORE["flexstore/storefront · Commerz 6-family, StorefrontFilamentPlugin, Health & Install Contributors"]
    CHAT["flexcms/chat · axiomasoft/chatom, Site Chat Spaces, ChatWidget Block, ChatFilamentPlugin"]
    STUDIO["studio/pickup · Custom Type Demo, AST-verified ProposalImporter"]
  end
  subgraph ECO["Axioma Soft Ecosystem (MIT, latest main 2026-12-26)"]
    PK["packman (core/schema/modules/panels/plugins/filament)"]
    CX["corex (core/access/media)"]
    AZ["azguard + azguard-filament (#138)"]
    VL["vaulter-core + vaulter-media (free MIT only)"]
    CM["commerz 6 families (main P6 + 1M scale indexes)"]
    CH["chatom (core)"]
    TH["@themeply/css"]
  end
  HOST --> CMS
  HOST -.-> OPT
  STORE --> CMS
  STORE --> CM
  CHAT --> CMS
  CHAT --> CH
  STUDIO --> CMS
  CMS --> CX
  CMS --> PK
  CMS --> AZ
  MEDIA --> VL
  RENDER --> TH
```

## 4. Invariants Preserved Throughout Refactoring
1. **Strict CMS vs Store vs Chat isolation:** Minimal `cms` profile contains zero `commerz*`, `storefront`, or `chatom` packages or tables.
2. **Free-only Vaulter:** Only MIT `axiomasoft/vaulter-core` and `axiomasoft/vaulter-media` are included (zero paid collaboration/AI/pro packages).
3. **Migration SHA-256 immutability:** Existing `**/database/migrations/*.php` files are never auto-formatted by Pint/Rector and remain cryptographically pinned in `schema-map.json`.
4. **Fail-closed security & zero-mock PG17 verification:** Two-cluster `app`/`control` isolation, Ed25519 trust verification, and deterministic reproducible builds remain strictly enforced.
5. **Supply-chain purity in `profiles/`:** Dev/QA tooling (PHPStan, Pint, Rector, PHPBench, Paratest, Deptrac/Dependency Analyser) lives exclusively in root `composer.json`, never in `profiles/{cms,store,studio}/composer.json`.
