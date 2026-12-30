# FlexCMS Platform Architecture Overview

## 1. Two-Tier Modular Topology

FlexCMS separates web-agnostic platform capabilities (`core/*`) from the CMS vertical (`packages/*`) and standalone products (`products/*`), built over 7 read-only MIT ecosystem libraries (`extra/vendors/*`):

```mermaid
flowchart TD
  Editions["editions/{cms,store,store-enterprise,agency}"] --> Products["products/store/* · products/chat"]
  Editions --> Packages["packages/* (12 FlexCMS)"]
  Products --> Bridge["products/store/cms-bridge"]
  Bridge --> Packages
  Products --> StoreCore["products/store/core (0 FlexCMS)"]
  StoreCore --> Core["core/* (17 CoreX)"]
  Packages --> Core
  Core --> Vendors["extra/vendors/* (7 read-only)"]
  Studio["studio/ (Studio\\*)"] --> Packages
  Studio --> Products
  Boot["bootstrapper/ (0 Laravel/vendor)"] -. "inline Verify/*" .-> TrustVerify["packages/trust/src/Verify/"]
```

### Layer Rules (Enforced by `tests/Arch/PackageDependencyArchTest.php`)
- **`extra/vendors/*` (7 read-only ecosystems):** `packman`, `azguard`, `vaulter`, `tenant`, `commerz`, `chatom`, `themeply` (`@themeply/css`). Zero upward imports into `FlexCMS\Foundation\*`, `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, or `App\*`.
- **`core/*` (17 web-agnostic `FlexCMS\Foundation\*` packages):** Zero imports from `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `Studio\*`, or `App\*`.
  - Mandatory runtime core: `core`, `schema`, `access`, `operations`, `media`, `panels`.
  - Optional capabilities: `tools` (MCP `2025-11-25`), `search`, `search-meilisearch`, `notifications`, `webhooks`, `scheduler`, `workflow`, `custom-fields`, `intl`, `import-export`, `tenancy` (SaaS only).
- **`packages/*` (12 `FlexCMS\*` packages):** `site`, `trust`, `setup`, `system`, `render`, `blocks`, `content`, `publication`, `media`, `forms`, `extensions`, `migrate`.
  - Strictly acyclic DAG. Zero imports from `FlexStore\*`, `Commerz\*`, `FlexChat\*`, `Chatom\*`, or `App\*`.
  - `packages/blocks` has zero imports from `Content`, `Publication`, `Render`, `Store`, or `Chat`.
  - `packages/extensions` never imports `Publication`.
  - `packages/migrate` never imports `FlexCMS\ImportExport\*` or `Commerz\*` (commerce sinks plug in via `CatalogProductSink` from `products/store/cms-bridge`).
  - `bootstrapper/src` and `packages/trust/src/Verify` have zero `Illuminate\*` or `Laravel\*` dependencies.
- **`products/*`:**
  - `products/store/core` (`FlexStore\Core\`): zero `FlexCMS\*` imports; integrates `commerz/{core,catalog,pricing,inventory,shipping,sales}` + `core/*`.
  - `products/store/cms-bridge` (`FlexStore\CmsBridge\`): connects Store catalog/blocks/importers to CMS.
  - `products/store/{promotions,b2b,subscriptions,stored-value}`: optional enterprise addons.
  - `products/chat` (`FlexChat\`): integrates `chatom/*` spaces, blocks, and Filament resources.

---

## 2. Ubiquitous Language & Canonical Glossary

Use one canonical term across PHP symbols, migrations, APIs, CLI, and docs:

| Concept | Canonical Term | Avoid / Legacy Synonyms |
|---|---|---|
| Authoring lifecycle | **Draft → Revision → Release** (`pub_releases`, `pub_heads`) | Generation, snapshot-head |
| Runtime execution scope | **`ExecutionContext` + `ScopeDimension`** (`Site`, `Tenant`, `Central`) | `SiteScope`, `WorkPrincipalAuthority` |
| Identity | **`Principal`** (6 `PrincipalKind` values: `Staff`, `Customer`, `ApiToken`, `AiAgent`, `System`, `Guest`); **`StaffUser`** (`users`) vs **`Customer`** (`customers`) | Shared `sit_users`, `User` catch-all |
| Authorization | **`AccessChecker` / `AzGuard`** (`azg_*` tables, `AccessDecision`) | `MatrixPanel`, `aut_*`, `isAdminBypass`, `overrideAccess` |
| Site & host routing | **`Site` + `SiteBinding` + `SiteGroup`** | `sit_sites`, implicit primary fallback |
| Editorial records | **`Document` + `DocumentVariant`** (`cms_documents`, `cms_document_variants`), **`Blueprint`** (`cms_blueprints`, code-first `TypeDefinition`) | `Node` (in public APIs), DB-only EAV |
| Media & DAM | **`Asset` (`med_files`), `Variant` (`med_variants`), `Placement` (`cms_med_placements`), `Tombstone` (`med_tombstones`)** | `MediaGrant`, `mga_*` |
| Customization layer | **`studio/` (`Studio\*`)**, `override.json` with SHA-256 baseline (`CheckOverride`) | `projects/s1/`, unverified view forks |
| Distribution | **`Edition`** (`editions/{cms,store,store-enterprise,agency}`) | `profiles/` |
| Portable site export | **`SiteBundle` v2** (`packages/migrate`) | `flexcms-site-bundle/1` |

---

## 3. Content, Rendering & Publication Model

### Three-Layer Content Storage
1. **Code-first Blueprints (`packages/content/src/Blueprints/` & `studio/content-types/`):** Structured types (`Single`, `Collection`, `Structure`, `Taxonomy`, `Global`) compile deterministically to PostgreSQL 17 tables (`ct_*`), readonly PHP 8.5 DTOs, JSON Schema, and Filament/MCP metadata. In production, `allow_schema_changes=false`.
2. **Documents, Blocks & Globals (`cms_documents`, `cms_document_variants`):** Pages, menus, shared sections, and typed site globals store sparse block overrides (`false`/`null`/`0`/`[]` are preserved explicitly; reset deletes the key). Narrowed schema limits halt release preparation rather than silently clamping data.
3. **Optional Runtime Custom Attributes (`custom_attrs` JSONB + `core/custom-fields`):** Zero-DDL escape hatch indexed via PostgreSQL 17 `GIN (jsonb_path_ops)` without EAV join explosion.

### 4-Layer Theme & Block Cascade (`packages/render`)
Variant resolution follows **exact-variant-before-layer** across `Code → Theme → Studio/Section → Local` with deterministic SHA-256 override drift verification (`CheckOverride`, CLI `flex:theme:audit`).
- Public rendering is stateless Blade SSR with zero public JS by default (`TemplateGuard`).
- Visual editor click-to-edit uses server-issued preview markers (`data-fx-block` / `data-fx-field`) emitted strictly in `RenderMode::Preview` — **0 bytes overhead in `RenderMode::Public`**.

### Atomic Releases & Caching (`packages/publication`)
- Every site has a single atomic release pointer (`pub_heads`) updated in one PostgreSQL transaction alongside canonical/redirect/410 routes (`pub_routes`, 1536-byte NFC-normalized unique keys).
- Rollback creates or switches to a verified prior release pointer without mutating history.
- Caching uses `CacheEnvelope` (`ReleaseSnapshot` | `LiveTagged` | `Interactive`) with fail-closed revocation checks: any page containing revocable media or restricted blocks never serves stale public cache after revocation.

---

## 4. Module SDK & Offline Compilation

- Modules implement `Packman\Modules\Contracts\Definition\ModuleDefinition` plus `With*` facets (`WithSchema`, `WithPanels`, `WithPermissions`, `WithOperations`, `WithRoutes`, etc.) and declare `extra.packman.module` in `composer.json`.
- `php artisan flex:modules:compile` runs offline during build with **zero DB access** and writes closure-free PHP manifests (`bootstrap/cache/flex-modules.php`).
- Lifecycle transitions acquire PgBouncer-safe `pg_try_advisory_xact_lock` + `sys_lifecycle_locks` and pass through fail-closed `ModuleActivationGate` (never `AllowAllActivationGate` or raw `ModuleLifecycle` rebinding).
- `ExecutionContext` runs in `IsolationMode::Single` (`0` SQL RLS overhead) for `single_site` and `multi_site`, and `IsolationMode::Tenant` (`axiomasoft/tenant-postgres` schema/DB isolation with `pg_temp` last) strictly for SaaS.

---

## 5. Operations, OpenAPI & Opt-In MCP (`2025-11-25`)

- Canonical mutations and queries route through `core/operations` (`LocalOperationExecutor`, Draft-09 `Idempotency-Key` in `sys_api_idempotency`, RFC 9457 `application/problem+json`).
- AI agents interact via `FlexCMS\Tools\Mcp\Laravel\McpToolEndpoint` (HTTP `/mcp/v1` and CLI `php artisan flex:mcp:serve` over `stdio`), supporting `initialize`, `tools/list`, `tools/call`, `resources/list`, `resources/read`, and `prompts/list`.
- Tools are **opt-in** via `#[McpExposure]`. `AiAgentPolicyGuard` hard-blocks direct `publish`, `delete`, `rbac`, `license`, and `recovery` actions (`403 ai_action_forbidden`); agents create drafts and submit `ApprovalBatch` requests for human review via `/admin/approvals/{batchId}`.
