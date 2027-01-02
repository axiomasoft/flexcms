# FlexCMS Invariants, Data Ownership & Security Architecture

This document distills all durable security, data ownership, locking, UI safety, and vendor boundary invariants enforced by FlexCMS and `tests/Arch/*` (with zero extra allowlists verified by `ZeroArchAllowlistTest`).

---

## 1. Single-Writer Table Ownership & Lock Ordering

Every table prefix has exactly **one** writer package (enforced by `tests/Arch/TableOwnershipArchTest.php`):

| Prefix / Table | Owner Package | Scope |
|---|---|---|
| `mod_`, `scp_` | `core/foundation` (`axiomasoft/packman-modules`) | Dedicated(`control`) / Central / Tenant |
| `rt_` | `core/runtime` | Tenant |
| `trs_` | `core/trust` | Tenant |
| `stp_` | `core/setup` | Tenant |
| `sys_` | `core/system` / `core/foundation` / `core/outbox` | Dedicated(`control`) / Tenant |
| `tnt_` (incl. `tnt_user_profiles`) | `core/tenancy` | Tenant |
| `users`, `customers`, `sessions` | `core/identity` | Tenant |
| `med_` | `core/dam` | Tenant |
| `srch_` | `core/search` | Tenant |
| `xfer_` | `core/import-export` | Tenant |
| `intl_` | `core/intl` | Tenant |
| `ext_` | `core/extensions` | Tenant |
| `site_` (incl. `site_sites.app_id`) | `packages/site` | Tenant |
| `cms_med_` | `packages/media` | Tenant |
| `cms_`, `ct_` | `packages/content` | Tenant |
| `pub_` | `packages/publication` | Tenant |
| `seo_` (`seo_meta_revisions` CHECK excludes `content.document`) | `packages/seo` | Tenant |
| `frm_` | `packages/forms` | Tenant |
| `cht_` | `packages/chat` | Tenant |
| `bnd_` | `packages/bundle` | Tenant |
| `azg_` | `extra/vendors/azguard` | Central / Tenant |
| `tenant_pg_` | `extra/vendors/tenant` | Central |
| `v_` | `extra/vendors/vaulter` | Tenant |
| `chatom_` | `extra/vendors/chatom` | Tenant |

### `SchemaGroupExecutor` Scope Ordering
Migrations are never loaded via `loadMigrationsFrom()` and never executed in web requests. `FlexCMS\Schema\Execution\SchemaGroupExecutor` applies schema sets strictly in order:
1. `Dedicated('control')`
2. `Central`
3. `Tenant`

### Global Lock Ordering (`READ COMMITTED`)
To prevent deadlocks across concurrent releases, module lifecycle operations, and outbox relays, always acquire locks in strict ascending order:
1. Release / Module lifecycle locks (`pg_try_advisory_xact_lock`, `sys_lifecycle_locks`).
2. Installation and site rows (`sys_installations` → `site_sites`).
3. Domain entity groups ordered deterministically by primary key (`ORDER BY id`).
4. External side effects (webhooks, CDN purge, signed outbox HTTP relay) **strictly after `COMMIT`**.

---

## 2. Host, Identity, Topology & Authorization Invariants

- **Strict `Host → App → Site → 421 Misdirected Request`:** Unknown `Host` headers or mismatched `app_id` bindings are rejected with `421` by `ResolveSite` and `TrustHostsMiddleware` — never falling back to a "primary" site. `TrustProxiesConfig` restricts forwarded headers to explicitly configured proxies.
- **Separated Guard & Cookie Isolation:** `StaffUser` (`staff` guard, `__Host-staff_sid`) and `Customer` (`customer` guard, `__Host-customer_sid`) live in `core/identity` with separate Eloquent tables, providers, and cookies. `Customer` never implements `AzGuardSubject` or `FilamentUser`. SaaS extensions reside in `tnt_user_profiles` (`core/tenancy`, prerequisite: `flexcms/identity:tenant`).
- **Location-Transparent `OperationBus` & `BusInTransactionGuard`:** Calling `OperationBus::dispatch()` while `transactionLevel() > 0` fails with HTTP `409` `bus_in_transaction` across **all** topologies (`classic`, `modular-box`, `distributed`) unless the operation is a read-only local query or annotated `#[AllowInTransaction]` (forbidden on `wire:*` routes in every profile).
- **Portable PG 17+ `WireCommandStore`:** Uses a single PostgreSQL 17+ SQL contract with zero server-version branching, non-blocking `pg_try_advisory_xact_lock`, InitPlan RLS (`SET LOCAL ROLE` + `set_config(..., true)`), advisory-locked `purge()`, and strict RFC 8785 JCS canonicalization rejecting duplicate JSON keys (`400 duplicate_json_key`).
- **Dual Enforcement on `/admin`:** `AdminPanelProvider` unconditionally enforces both `PackmanFilamentPlugin::enforce(true)` and `AzGuardPlugin::enforce(true)` with the `packman.panel` middleware alias. Forbidden bypass symbols (`enforce(false)`, `isAdminBypass`, `overrideAccess`, `MatrixPanel`) are rejected by `ZeroArchAllowlistTest`.
- **Fail-Closed Everywhere:** Authorizers (`ContentAuthorizer`, `PublicationAuthorizer`, `SeoMetaTabSlot`, `Extensions\Access`, `MediaController`) deny access when `AccessChecker` is unbound or when the actor lacks the required scoped permission.
- **Cross-Site Record Isolation:** Site-scoped models implement `ProvidesAccessScope`, Filament Resources filter `getEloquentQuery()` by active `ExecutionContext` scope, and `FlexGlobalSearchProvider` applies scope filtering directly to the executed query.
- **MCP Dual-Identity Audit:** AI agent calls enforce `delegating_user ∩ agent_ceiling`, write dual-identity audit rows (`actor_kind = 'ai_agent'`, `agent_client_id`, `delegating_user_id`), and require human approval via `/admin/approvals/{batchId}` for high-impact actions.

---

## 3. Media / DAM Security Invariants (`core/dam` & `packages/media`)

1. **Delivery policies (`docs/deploy/nginx-media.conf`)**
   - Revocable page images use `/media/placement/` and staff previews use `/media/preview/`. Always route both through the application with cache bypass. Recheck the live source before returning WebP bytes. Exclude these originals from public trees and purge historical copies before switching readers.
   - The following static publication rules apply only to separately public files.
   - `/media/p/{site}/{shortId}/v{ver}-{specHash}/{slug}-{w}w.{ext}` — public immutable derivative (`max-age=31536000, immutable`), served via Nginx `0%` PHP-FPM on cache hit or generated on miss.
   - `/files/{site}/{slug}.{ext}` — public stable alias (`max-age=3600, must-revalidate`, **never** `immutable`).
   - `/media/s/...` (protected) and `/media/x/...` (private) — authenticated via `AzGuard` + site scope + `med_tombstones`, streamed with `0` bytes PHP body via `X-Accel-Redirect` to internal `/_internal_media/` (`private, no-store`).
2. **Pre-Decode Image Guards:** Enforce `≤ 50 MP`, `≤ 12000 px` per axis, `≤ 5` channels before raster decode. Rotate by EXIF orientation **before** stripping all EXIF/IPTC/XMP metadata on processed outputs.
3. **5-Layer SVG Defense (`CVE-2026-107380`):** Strip `<!DOCTYPE>`, `<!ENTITY>`, `<script>`, `javascript:`/`data:` URIs, event attributes, and `<foreignObject>` via `SvgSanitizer`; serve SVG with strict `Content-Security-Policy: default-src 'none'; sandbox` and `X-Content-Type-Options: nosniff`.
4. **FFI Isolation:** Public `php-fpm` pools must set `php_admin_value[ffi.enable] = false`; `libvips` FFI is restricted to isolated CLI workers.
5. **Revocation Beats Rollback & Cache:** Revoked assets record a site-scoped `med_tombstones` row AND an external `RestrictionJournal` entry so `410 Gone` (0 bytes, ignoring `If-None-Match`) persists even after PostgreSQL PITR restore.

---

## 4. Filament 5, Livewire 4 & `core/admin-kit` Safety Rules

- Never wrap Livewire modals, slide-overs, or block inspectors in `@island` (enforced by `VisualEditorBladeGuardTest`).
- Guard concurrent host and slot edits with atomic optimistic locking (`FormSlotHandler` + `WHERE version = ?` returning `409 version_conflict` identifying `host` or `slot:<id>` and rolling back the host write on slot conflict).
- Publish module assets exclusively from the compiled manifest `bootstrap/cache/flex-admin-assets.php` via `renderHook(HEAD_END)` with CSP nonce and SRI integrity attributes.
- Media selection uses `MediaPickerField` (`slideOver`) over `core/dam` with fail-closed `dehydrateStateUsing` asset verification.
- Sanitize all white-label brand colors via `ThemeColorSanitizer::sanitize()` before rendering CSS custom properties.
- Never expose inline-editable table columns (`TextInputColumn`, `ToggleColumn`) on `AzGuard`-protected tables without per-action authorization checks.
- Wrap dashboard widgets in `SafeWidgetBoundary` so a single widget error cannot break `/admin`.

---

## 5. Forbidden Antipatterns

Enforced by `tests/Arch/*`:
1. No upward imports (`extra/vendors/*` → `foundation`/`platform` → `cms` → `app/`).
2. No cross-package `\Internal\` imports (`InternalEncapsulationArchTest`).
3. No `loadMigrationsFrom()` or web-request DDL (`NoAutoMigrationsArchTest`).
4. No `env()` calls outside `config/*.php` (`NoEnvOutsideConfigArchTest`).
5. No Pest test syntax (`NoPestUsageArchTest`); PHPUnit 12 strictly.
6. No direct edits inside `extra/vendors/*` (`VendorReadOnlyArchTest`).
7. No auth bypasses, extra allowlists, or skipped tests in `tests/Arch/*` (`ZeroArchAllowlistTest`).
8. No `class_exists()` hacks to cross domain boundaries — use explicit contracts/registries.
9. Never rebind `ModuleLifecycle` bypassing `GuardedModuleLifecycle`, never use `AllowAllActivationGate`, and never duplicate PSR-4 prefixes (`Psr4UniquenessArchTest`).
10. Never store `content.document` rows in `seo_meta_revisions` (enforced by repository guard and PostgreSQL `CHECK` constraint).

---

## 6. Standard RFC 9457 Problem Codes (`application/problem+json`)

| Code | HTTP | Meaning |
|---|---|---|
| `validation_failed` | `422` | Input DTO / JSON Schema validation failure |
| `missing_idempotency_key` | `422` | Missing required `Idempotency-Key` (uniform for `local` and `wire`) |
| `idempotency_scope_mismatch` | `409` | Idempotency key bound to a different actor/scope/operation |
| `idempotency_payload_mismatch` | `409` | Idempotency key bound to a different JCS payload hash |
| `command_in_progress` | `409` | Non-blocking `pg_try_advisory_xact_lock` not acquired |
| `version_conflict` | `409` | Optimistic lock conflict (source: `host` or `slot:<id>`) |
| `policy_epoch_drift` | `409` | Stale access/policy epoch during command execution |
| `bus_in_transaction` | `409` | `OperationBus::dispatch()` called inside an open DB transaction without `#[AllowInTransaction]` |
| `misdirected_host` | `421` | Unknown `Host` or mismatched `app_id` binding |
| `forbidden` / `ai_action_forbidden` | `403` | `AzGuard` denial, `envLocked` write attempt, or blocked AI action |
| `asset_revoked` | `410` | Revoked media asset (`med_tombstones` / `RestrictionJournal`) |
| `write_barrier_active` | `503` | Write barrier active during upgrade or recovery |
| `topology_route_unavailable` | `503` | Target `appSlug` route missing in `OperationBus` |

---

## 7. Active Upstream Base Vendors (`extra/vendors/*`, 6 total)

All 6 vendors are read-only SHA-256-verified snapshots synced strictly from upstream repositories (`axiomasoft/*` Composer names preserved with zero aliasing):

| Vendor | Kind | Status / Integration Note |
|---|---|---|
| `packman` | Composer | Universal module/schema/panel contracts; host compilation in `core/foundation/src/Modules` & `core/schema` |
| `azguard` | Composer | RBAC, scopes & audit; separate `central`/`tenant` scope runs in `SchemaGroupExecutor` |
| `tenant` | Composer | `IsolationMode` & PostgreSQL DB-per-account isolation (`distributed` profile only; forbidden in `modular-box` and `cms`/`agency`) |
| `vaulter` | Composer | Encrypted media storage; explicit DI scanner bridge in `core/dam/src/MediaServiceProvider.php` |
| `chatom` | Composer | Messaging/comments/forum engine consumed by built-in `packages/chat` (with offline console provider guard) |
| `themeply` | npm (`@themeply/css`) | CSS reset & token baseline verified via SHA-256 provenance in `build-platform-dist.php` |
