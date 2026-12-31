# FlexCMS Ecosystem Architecture Overview

## 1. Five Canonical Entities (Ontology)

FlexCMS and FlexCRM share a single platform ontology of five canonical entities across PHP 8.5/8.6, PostgreSQL 17/19, Operations/Wire/MCP contracts, Filament 5 AdminKit, and Nuxt 4 SPA:

| Entity | Definition | Location | Owned Tables? |
|---|---|---|---|
| **`App`** (`AppDescriptor`, `AppId`) | Deployable Laravel composition root mounting modules, routes, guards, and typed `AppSettingsDto` | `app/` (`classic`), `apps/<slug>/` (`modular-box` / `distributed`) | Yes: `rt_apps`, `rt_app_module_bindings` (`core/runtime`) |
| **`Site`** (`SiteRef`, `SiteSettingsDto`) | CMS public web channel (domains, `path_prefix`, locales, theme, atomic release pointer) belonging to one `App` (`site_sites.app_id`) | `packages/site` (`ScopeDimension($tenantId, 'site', $siteId)`) | Yes: `site_groups`, `site_sites`, `site_bindings` |
| **`Module`** (`ModuleDefinition` + `ModuleContract`) | Isolated domain unit with single-writer table ownership, operations, permissions, settings schema, events, and declarative UI contributions | `core/*`, `packages/*`, `modules/<cell>/<Name>/`, external Composer packages (`flexstore/*`) | Yes (strictly one writer package per table) |
| **`Component`** | Typed reusable UI unit (`SsrBlock` \| `AdminWidget` \| `SpaPlacement`) | `packages/blocks`, `core/admin-kit`, `<module>/blocks/`, SPA components | **No** (zero owned tables, zero direct SQL mutations) |
| **`Package`** | Any Composer library declaring `extra.flexcms.layer` (`foundation` \| `platform` \| `cms`) | `core/*`, `packages/*`, `extra/vendors/*`, `vendor/*` | Optional |

### `App` vs `Site` Separation
- **`core/runtime` (`rt_apps`):** platform-layer entity present across all products. `ExecutionContext` always carries `appId`.
- **`packages/site` (`site_sites.app_id`):** CMS-layer public delivery channel. Host routing strictly resolves **`Host → App → Site → 421 Misdirected Request`** (never implicit fallback to a primary site). Non-CMS apps incur zero `site_*` tables, queries, or runtime overhead.
- DNS/wire-safe slugs follow `^[a-z][a-z0-9-]{1,63}$` (no underscores); optimistic locking uses `version`; schema version uses `schema_version`.

---

## 2. Monorepo Layout & Layer Rules

```mermaid
flowchart TD
  Editions["editions/{platform-core,cms,agency}"] --> Packages["packages/* (10 CMS layer)"]
  Editions --> Core["core/* (28 foundation/platform)"]
  Packages --> Core
  Core --> Vendors["extra/vendors/* (6 read-only base vendors)"]
  Studio["studio/ (Studio\\*)"] --> Packages
  Boot["bootstrapper/ (0 Laravel/vendor)"] -. "inline Verify/*" .-> TrustVerify["core/trust/src/Verify/"]
```

Enforced dynamically by `tests/Arch/PackageDependencyArchTest.php` and `tests/Arch/Psr4UniquenessArchTest.php` via `extra.flexcms.layer`:

- **`extra/vendors/*` (6 read-only base vendors):**
  - 5 Composer ecosystems keeping canonical upstream `axiomasoft/*` package names: `packman`, `azguard`, `tenant`, `vaulter`, `chatom`.
  - 1 npm ecosystem: `themeply` (`@themeply/css`).
  - Zero upward imports into `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `FlexCrm\*`, or `App\*`.
- **`core/*` (28 `foundation` & `platform` packages) + `bootstrapper/`:**
  - `access`, `admin-kit`, `custom-fields`, `dam`, `extensions`, `foundation`, `identity`, `import-export`, `intl`, `kernel`, `notifications`, `operations`, `outbox`, `panels`, `runtime`, `scheduler`, `schema`, `sdk`, `search`, `setup`, `system`, `tenancy`, `testing`, `tools`, `trust`, `webhooks`, `wire`, `workflow`.
  - Zero imports from `cms`-layer packages, `FlexStore\*`, `FlexChat\*`, `FlexCrm\*`, `Studio\*`, or `App\*`.
  - `bootstrapper/src` and `core/trust/src/Verify` have zero `Illuminate\*` or `Laravel\*` dependencies.
- **`packages/*` (10 `cms`-layer packages):**
  - `blocks`, `bundle`, `chat` (built-in over `chatom`), `content`, `forms`, `media`, `publication`, `render`, `seo` (built-in, revision-attached), `site`.
  - Strictly acyclic DAG. Zero imports from `FlexStore\*`, `FlexChat\*`, `FlexCrm\*`, or `App\*`.
  - `packages/blocks` has zero imports from `Content`, `Publication`, `Render`, `Store`, or `Chat`.
  - `core/extensions` never imports `Publication`.
- **3 Extracted External Repositories** (tagged at `pre-extraction-p09`, verified in `docs/extraction-receipts/*.json`):
  - `flexstore` (commercial commerce platform).
  - `flexcms-bitrix-migrate` (Bitrix migration package).
  - `flexcms-search-meilisearch` (optional Meilisearch adapter).
  - WordPress WXR migration has been permanently removed.
- **3 Deterministic Editions & Signed Distribution:**
  - `editions/platform-core` (MIT foundation/platform subset), `editions/cms`, `editions/agency`.
  - Signed offline Composer `type: "artifact"` distribution (`build/platform-dist/`, built and verified by `tools/release/build-platform-dist.php` and `tools/release/verify-platform-dist.php`) using Ed25519 signatures over RFC 8785 JCS and `trust/keys.json` profiles (`prod`, `pipeline`, `dev`).

---

## 3. Three Global Deployment Topologies (`RuntimeTopology`)

Topology is declared once per installation in `bootstrap/cache/flex-topology.php`:

| Property | `classic` (Shared Hosting) | `modular-box` (Single PG DB Box) | `distributed` (Zero-Trust Cloud) |
|---|---|---|---|
| Isolation | `IsolationMode::Single` (0 SQL RLS) | Full `ENABLE + FORCE` InitPlan RLS (`acc_<hex>`, self-signed Ed25519 `tenant_binding`, no `CREATEDB`) | `IsolationMode::Tenant` (DB-per-account + `tenant/postgres`) |
| `OperationBus` | `local` (`OperationPipeline`) + `BusInTransactionGuard` | `local` with `SET LOCAL ROLE` + fresh GUCs per hop | `wire:<appSlug>` (HMAC-SHA256 + RFC 8785 JCS) |
| `core/outbox` driver | `ClassicOutboxDriver` (`sys_outbox_events`, lease, ordering, `sys_outbox_receipts`) | `ClassicOutboxDriver` or `PartitionedPgOutboxDriver` | `PartitionedPgOutboxDriver` (daily partitions, DirtySet, `FencedConsumer`, `IntentWorker`) |
| HTTP runtime | PHP-FPM (`pm.max_requests = 500`), `strictBackendAffinity = false` | `pm.max_requests = 1` default, `octaneAllowed = false` | `pm.max_requests = 1`, `octaneAllowed = false`, `strictBackendAffinity = true` |
| Scheduler lock | `database` | `database` or `redis` | `redis_locks` (`alwaysOnOneServer`) |
| Problem JSON routes | `api_wire_only` (HTML routes render normally) | `api_wire_only` | `all` |

---

## 4. Location-Transparent `OperationBus` & Two-Layer AdminKit

### `OperationBus` (`core/operations`) & `WireCommandStore` (`core/wire`)
- Single `OperationPipeline` and `OperationContext` serve both `local` and `wire:<appSlug>` routes compiled closure-free by `TopologyCompiler`.
- `BusInTransactionGuard` rejects `OperationBus::dispatch()` inside an open database transaction (`transactionLevel() > 0`) across **all** topologies with HTTP `409` `bus_in_transaction`, unless the operation is a read-only local query or explicitly annotated `#[AllowInTransaction]` (enforced local-only across every profile).
- Missing required `Idempotency-Key` uniformly yields HTTP `422` `missing_idempotency_key`; unknown routes yield HTTP `503` `topology_route_unavailable`.
- `WireCommandStore` uses one portable PostgreSQL 17+ SQL contract (zero server-version branching), non-blocking `pg_try_advisory_xact_lock`, InitPlan RLS, RFC 8785 JCS payload hashing, and duplicate JSON key rejection (`400 duplicate_json_key`).

### Two-Layer AdminKit (`core/panels` + `core/admin-kit`)
- **`core/panels` (surface-agnostic):** `NavigationRegistry` (lazy `NavTarget::page()`), `SlotRegistry` (`FormSlotHandler` with `Atomic | Outbox` coordination), `SettingsSchemaRegistry`, `SearchProviderRegistry`, and `AppPlacementRegistry`. Supports both Filament 5 and Vue/Nuxt 4 SPA renderers.
- **`core/admin-kit` (Filament 5 / Livewire 4):** reusable base classes, `MediaPickerField` over `core/dam`, `JsonSchemaSettingsForm`, and compiled-only asset publishing via `renderHook(HEAD_END)` with CSP nonce and SRI (`bootstrap/cache/flex-admin-assets.php`).
- **`packages/seo`:** attaches revision-isolated SEO metadata to `content.document` via `FormSlotHandler` (zero rows in `seo_meta_revisions` for `content.document`, enforced by both repository guard and PostgreSQL `CHECK` constraint), and stores non-CMS entity SEO revisions with CAS `409 version_conflict` (`source: slot:seo`).

---

## 5. Typed Settings Cascade

- **CMS hierarchy:** `global → tenant → app → site`.
- **CRM hierarchy:** `global → plan_app → account → company → department → active_role → user`.
- Secrets declare `x-flex-secret` and are stored as `XChaCha20-Poly1305` `$enc` envelopes; level scoping uses `x-flex-levels`.
- Guest reads apply `forGuest` filtering strictly after resolution; payloads enforce a 64 KB `octet_length` budget and optimistic locking via `expectedVersion`.

---

## 6. Content, Rendering, Publication & Media

- **Content (`packages/content`):** code-first Blueprints (`ct_*`), sparse block overrides in `cms_documents` / `cms_revisions`, optional `custom_attrs` JSONB (`core/custom-fields`) indexed via `GIN (jsonb_path_ops)`.
- **Rendering (`packages/render`, `packages/blocks`):** exact-variant-before-layer cascade (`Package → Parent Theme → Theme → Studio`), stateless Blade SSR (`0` public JS by default), preview markers emitted solely in `RenderMode::Preview`.
- **Publication (`packages/publication`):** atomic per-site release pointer (`pub_heads`), NFC-normalized `pub_routes` (≤ 1536 bytes), `CacheEnvelope` with fail-closed revocation.
- **Media (`core/dam` + `packages/media`):** `med_files`, `med_variants`, `med_tombstones` (`core/dam`) and public delivery placements `cms_med_placements` (`packages/media`).
- **Portable Export (`packages/bundle`):** `SiteBundle` v2 (`bnd_jobs`, `bnd_cursors`, disjoint UUIDv7 `IdRemapper`).
- **Identity (`core/identity`):** isolated `StaffUser` (`users`, `__Host-staff_sid`) and `Customer` (`customers`, `__Host-customer_sid`), shared `sessions`; SaaS profile extensions live in `tnt_user_profiles` (`core/tenancy`).

---

## 7. Operations, OpenAPI & Opt-In MCP (`2025-11-25`)

- Canonical mutations and queries execute via `core/operations` (`LocalOperationExecutor`, Draft-09 `Idempotency-Key` in `sys_api_idempotency`, RFC 9457 `application/problem+json`).
- AI agents connect through `FlexCMS\Tools\Mcp\Laravel\McpToolEndpoint` (HTTP `/mcp/v1` and CLI `php artisan flex:mcp:serve` over `stdio`). Tools are opt-in via `#[McpExposure]`; `AiAgentPolicyGuard` hard-blocks `publish`, `delete`, `rbac`, `license`, and `recovery` actions (`403 ai_action_forbidden`).
