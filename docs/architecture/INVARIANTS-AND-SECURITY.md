# FlexCMS Invariants, Data Ownership & Security Architecture

This document distills all durable security, data ownership, locking, UI safety, and vendor boundary invariants enforced by FlexCMS and `tests/Arch/*`.

---

## 1. Single-Writer Table Ownership & Lock Ordering

Every table prefix has exactly **one** writer package (enforced by `tests/Arch/TableOwnershipArchTest.php`):

| Prefix | Owner Package | Scope |
|---|---|---|
| `mod_`, `sys_`, `scp_` | `core/core` (`axiomasoft/packman-modules`, `system` control) | Dedicated(`control`) / Central / Tenant |
| `azg_` | `extra/vendors/azguard` | Central / Tenant |
| `tenant_pg_` | `extra/vendors/tenant` | Central |
| `v_` | `extra/vendors/vaulter` | Tenant |
| `med_` | `core/media` | Tenant |
| `site_` | `packages/site` | Tenant |
| `trs_` | `core/trust` | Tenant |
| `stp_` | `core/setup` | Tenant |
| `sys_` | `core/system` | Tenant |
| `tnt_` | `core/tenancy` | Tenant |
| `users`, `customers`, `sessions` | `core/identity` | Tenant |
| `cms_med_` | `packages/media` | Tenant |
| `cms_`, `ct_` | `packages/content` | Tenant |
| `pub_` | `packages/publication` | Tenant |
| `frm_` | `packages/forms` | Tenant |
| `ext_` | `core/extensions` | Tenant |
| `mig_` | `packages/migrate` | Tenant |
| `str_` | `products/store/core` | Tenant |
| `cmz_` | `extra/vendors/commerz` | Tenant |
| `cht_`, `chatom_` | `products/chat` / `extra/vendors/chatom` | Tenant |

### `SchemaGroupExecutor` Scope Ordering
Migrations are never loaded via `loadMigrationsFrom()` and never executed in web requests. `FlexCMS\Schema\Execution\SchemaGroupExecutor` applies schema sets strictly in order:
1. `Dedicated('control')`
2. `Central`
3. `Tenant`

### Global 5-Level PostgreSQL 17 Lock Ordering (`READ COMMITTED`)
To prevent deadlocks across concurrent releases, checkouts, and module operations, always acquire locks in strict ascending order:
1. Release / Module lifecycle locks (`pg_try_advisory_xact_lock`, `sys_lifecycle_locks`).
2. Commerce sale-terms guard (`SaleTermsGuard`, advisory key `(1129142785, 1)`).
3. Installation and site rows (`sys_installations` → `site_sites`).
4. Domain entity groups ordered deterministically by primary key (`ORDER BY id`).
5. External side effects (webhooks, CDN purge, signed outbox HTTP relay) **strictly after `COMMIT`**.

---

## 2. Host, Identity & Authorization Invariants

- **Strict Host Resolution (`421 Misdirected Request`):** Unknown `Host` headers are rejected with `421` by `TrustHostsMiddleware` — never falling back to a "primary" site. `TrustProxiesConfig` restricts forwarded headers to explicitly configured proxies.
- **Separated Guard & Cookie Isolation:** `StaffUser` (`staff` guard, `__Host-staff_sid`) and `Customer` (`customer` guard, `__Host-customer_sid`) use separate Eloquent tables (`core/identity`), providers, and cookies.
- **Dual Enforcement on `/admin`:** `AdminPanelProvider` unconditionally enforces both `PackmanFilamentPlugin::enforce(true)` and `AzGuardPlugin::enforce(true)` with the `packman.panel` middleware alias. Forbidden symbols (`enforce(false)`, `isAdminBypass`, `overrideAccess`, `MatrixPanel`, `beforeGate() => true`) are rejected by `ZeroArchAllowlistTest`.
- **Fail-Closed Everywhere:** Authorizers (`ContentAuthorizer`, `PublicationAuthorizer`, `Extensions\Access`, `MediaController`) must deny access when `AccessChecker` is unbound or when the actor lacks the required site-scoped permission.
- **Cross-Site Record Isolation:** Site-scoped models implement `ProvidesAccessScope`, Filament Resources filter `getEloquentQuery()` by active `ExecutionContext` `site_id`, and `FlexGlobalSearchProvider` applies `site_id` filtering directly to the executed query.
- **MCP Dual-Identity Audit:** AI agent calls enforce `delegating_user ∩ agent_ceiling`, write dual-identity audit rows (`actor_kind = 'ai_agent'`, `agent_client_id`, `delegating_user_id`), and require human approval via `/admin/approvals/{batchId}` for high-impact actions.

---

## 3. Media / DAM Security Invariants (`core/media` & `packages/media`)

1. **Three Delivery Tiers (`docs/deploy/nginx-media.conf`):**
   - `/media/p/{site}/{shortId}/v{ver}-{specHash}/{slug}-{w}w.{ext}` — public immutable derivative (`max-age=31536000, immutable`), served via Nginx `0%` PHP-FPM on cache hit or generated on miss.
   - `/files/{site}/{slug}.{ext}` — public stable alias (`max-age=3600, must-revalidate`, **never** `immutable`).
   - `/media/s/...` (protected) and `/media/x/...` (private) — authenticated via `AzGuard` + site scope + `med_tombstones`, streamed with `0` bytes PHP body via `X-Accel-Redirect` to internal `/_internal_media/` (`private, no-store`).
2. **Pre-Decode Image Guards:** Enforce `≤ 50 MP`, `≤ 12000 px` per axis, `≤ 5` channels before raster decode. Rotate by EXIF orientation **before** stripping all EXIF/IPTC/XMP metadata on processed outputs.
3. **5-Layer SVG Defense (`CVE-2026-107380`):** Strip `<!DOCTYPE>`, `<!ENTITY>`, `<script>`, `javascript:`/`data:` URIs, event attributes, and `<foreignObject>` via `SvgSanitizer`; serve SVG with strict `Content-Security-Policy: default-src 'none'; sandbox` and `X-Content-Type-Options: nosniff`.
4. **FFI Isolation:** Public `php-fpm` pools must set `php_admin_value[ffi.enable] = false`; `libvips` FFI is restricted to isolated CLI workers.
5. **Revocation Beats Rollback & Cache:** Revoked assets record a site-scoped `med_tombstones` row AND an external `RestrictionJournal` entry so `410 Gone` (0 bytes, ignoring `If-None-Match`) persists even after PostgreSQL PITR restore.

---

## 4. Filament 5 & Livewire 4 UI Safety Rules

- Never wrap Livewire modals, slide-overs, or block inspectors in `@island` (enforced by `VisualEditorBladeGuardTest`).
- Guard concurrent edits with atomic optimistic locking (`WHERE lock_version = ?` + increment, halting Filament save on conflict).
- Media selection uses `MediaPickerField` (`slideOver`) with fail-closed `dehydrateStateUsing` asset verification.
- Sanitize all white-label brand colors via `ThemeColorSanitizer::sanitize()` before rendering CSS custom properties.
- Never expose inline-editable table columns (`TextInputColumn`, `ToggleColumn`) on `AzGuard`-protected tables without per-action authorization checks.
- Wrap dashboard widgets in `SafeWidgetBoundary` so a single widget error cannot break `/admin`.

---

## 5. Forbidden Antipatterns & Upstream Integration Traps

Enforced by `tests/Arch/*` and code review:
1. No upward imports (`extra/vendors/*` → `core/*` → `packages/*` → `products/*` → `app/`).
2. No cross-package `\Internal\` imports (`InternalEncapsulationArchTest`).
3. No `loadMigrationsFrom()` or web-request DDL (`NoAutoMigrationsArchTest`).
4. No `env()` calls outside `config/*.php` (`NoEnvOutsideConfigArchTest`).
5. No Pest test syntax (`NoPestUsageArchTest`); PHPUnit 12 strictly.
6. No direct edits inside `extra/vendors/*` (`VendorReadOnlyArchTest`).
7. No auth bypasses (`ZeroArchAllowlistTest`).
8. No `class_exists()` hacks to cross domain boundaries — use explicit contracts/registries.
9. Never rebind `ModuleLifecycle` bypassing `GuardedModuleLifecycle`, never use `AllowAllActivationGate`, and never model per-site declarative data packages as global `ExtensionPlugin`s (disabling a shared handler for one site must never disable the module globally).
10. Keep `orders.cart_id` non-unique (supports split/multi-order groups) while `cmz_cart_placements.cart_id` remains unique (`mode = 'single'`).

---

## 6. Standard RFC 9457 Problem Codes

All API, Operations, and MCP errors serialize as `application/problem+json` with stable machine codes:
- `validation_failed` (`422`), `missing_idempotency_key` (`400`), `idempotency_conflict` (`409`), `misdirected_host` (`421`)
- `forbidden` (`403`), `ai_action_forbidden` (`403`), `not_found` (`404`), `asset_revoked` (`410`), `write_barrier_active` (`503`)
- `stale_epoch_job` (`409`), `stale_epoch_response` (`409`), `blocked_missing_order` (`409`)

---

## 7. Active Upstream Vendor Tracking (`extra/vendors/*`)

| Vendor | Tracking Item | Host Fallback / Status |
|---|---|---|
| `packman` | Universal compile-time discovery facets, PG schema engine promotion, `AiContextContributor` SPI | Active host implementation in `core/foundation/src/Modules` & `core/schema` |
| `azguard` | Configurable `azguard.schema.scope` (`central \| tenant`) on `AzGuardSchemaSets` / `AuditSchemaSets` | Active host fallback in `SchemaGroupExecutor` (separate scope runs) |
| `vaulter` | Align `MediaModule` scan config key (`vaulter-media.scan.scanner` instead of `vaulter-drive.scan.scanner`) | Active explicit DI bridge in `core/dam/src/MediaServiceProvider.php` |
| `commerz` | `cmz_checkout_offers` composite FK, prune index, immutability trigger | **Synced & active** in `extra/vendors/commerz` |
