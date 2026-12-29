# FlexCMS v2 Production Release & Operations Checklist

Release baseline: Architecture v2 (Phases P01–P12). All commands run inside the pinned runtime `flexcms-t01:p1` (`PHP 8.5.13`) via `plan/supervisor-kit/vnext-run-qa.sh`.

## 1. Pre-Release CI Gates (All Required Exit 0)

- [ ] **14 legacy directories removed:** `extra/corex`, `tools/schema`, `installer`, `profiles`, `packages/delivery`, `packages/sites`, `packages/media-publication`, `packages/studio-pickup`, `packages/storefront`, `packages/chat`, `core/chat`, `app/Bridge`, `app/Publication`, `app/Compat/LegacySites`.
- [ ] **Read-only vendors verified (`A1`):** `plan/supervisor-kit/vnext-run-qa.sh vendor-verify` passes SHA-256 checks for all 7 vendors (`packman`, `azguard`, `vaulter`, `tenant`, `commerz`, `chatom`, `themeply`).
- [ ] **Full QA pipeline:** `plan/supervisor-kit/vnext-run-qa.sh qa` passes Pint, Rector dry-run, PHPStan Level 8 (`strict-rules` + Larastan), `composer-dependency-analyser`, Blade QA, theme tokens, unit, arch, templates, and CI workflow pin checks.
- [ ] **PostgreSQL 17 integration & acceptance:** `plan/supervisor-kit/vnext-run-qa.sh pg` passes all disjoint vNext suites (`filament`, `feature-cms`, `feature-studio`, `feature-chat`, `feature-store`, `acceptance-p6`, `performance`).
- [ ] **4-edition deterministic offline build:** `plan/supervisor-kit/vnext-run-qa.sh exec make release-check` confirms two independent offline builds produce bit-for-bit identical `tree` and `application.zip` SHA-256 digests across `cms`, `store`, `store-enterprise`, and `agency`.
- [ ] **Acceptance report generated:** `build/manifests/acceptance-report.json` confirms `journeysPassed == 10`, `editionsBuilt == 4`, `legacyDirsRemaining == 0`.
- [ ] **Arch allowlists cleared:** `ZeroArchAllowlistTest`, `ZeroLegacyDirectoriesTest`, `EditionIsolationTest`, `InternalEncapsulationArchTest`, `TableOwnershipArchTest`, `AzGuardSurfaceTraitArchTest`, `NoAutoMigrationsArchTest`, `NoEnvOutsideConfigArchTest`, `StageOneZeroDepArchTest`, `StoreCoreIsolationArchTest`, `VendorReadOnlyArchTest`, `VisualEditorBladeGuardTest` are all green.

## 2. Editions Isolation Matrix (`K01`)

| Edition | `corex/tenancy` / `tenant/{laravel,panels,postgres}` | `commerz/*` | `examples/*` | `dev` packages | Extra |
|---|:---:|:---:|:---:|:---:|---|
| `editions/cms` | 0 | 0 | 0 | 0 | Base 12 `flexcms/*` packages + `tenant/core` runtime contract |
| `editions/store` | 0 | 6 base | 0 | 0 | Base + `flexstore/{store-core,cms-bridge}` |
| `editions/store-enterprise` | 0 | 6 base + 4 addons | 0 | 0 | + `promotions`, `b2b`, `subscriptions`, `stored-value` |
| `editions/agency` | 0 (default) | 0 (default) | 0 | 0 | Base + `symfony/yaml` |

Each release artifact under `editions/<edition>/<tree>/` includes `sbom.json`, `license-exceptions.json`, `graph.json`, `tree.json`, `inventory.json`, `assets.json` (`javascript: []`), `edition.json`, `plan.json`, `composer.json`, `composer.lock`, `application.zip`, and `manifest.json`.

## 3. Media/DAM & Web Server Security (`docs/deploy/nginx-media.conf`)

- [ ] `/media/p/` served directly by Nginx with `0%` PHP-FPM, `Cache-Control: public, max-age=31536000, immutable`, `X-Content-Type-Options: nosniff`, and SVG sandbox CSP.
- [ ] `/files/` served directly by Nginx with **no** `immutable` header (`max-age=3600, must-revalidate`).
- [ ] `/media/s/` and `/media/x/` routed through PHP (`AzGuard` + `med_tombstones` check) and streamed via `X-Accel-Redirect` to internal `/_internal_media/` with `proxy_cache_bypass 1` and `private, no-store`.
- [ ] Public `php-fpm` pool explicitly sets `php_admin_value[ffi.enable] = false`. Image processing via `libvips` FFI is restricted to isolated CLI queue workers only.
- [ ] SVG upload sanitization (`SvgSanitizer` / `enshrined/svg-sanitize`) blocks `<!DOCTYPE`, `<!ENTITY`, scripts, and `CVE-2026-107380` vectors.

## 4. Database Topology & Schema Governance (`PG 17`)

- [ ] Independent PostgreSQL 17 clusters deployed for `app` and `control` (distinct `pg_control_system().system_identifier`).
- [ ] `topology.json` configured with verified `systemIdentifier`, `database`, and `recoveryGroup` for both `app` and `control`; `IndependentControlStore` rejects aliased clusters (`system.control_aliases_app_cluster`).
- [ ] `SchemaGroupExecutor` applies schema sets strictly by scope order: `Dedicated` → `Central` → `Tenant`.
- [ ] Continuous WAL archiving and tested base backups enabled on both `app` and `control` clusters (PITR target RTO ≤ 30 min).
- [ ] Runtime `loadMigrationsFrom()` and web-request DDL are forbidden (`NoAutoMigrationsArchTest`).

## 5. Runtime, Cron, Queue Workers & Octane

- [ ] `php artisan flex:modules:compile` executed offline during build (zero DB access, zero `Closure` instances in compiled registry).
- [ ] Queue workers running for: media derivative transforms, 5-stage media GC, signed outbox relay (`GET`-first on attempt ≥ 2, distinct `sendSecret` / `replySecret`), forms retention pruning, and async import jobs.
- [ ] Octane / persistent workers wrap every request and job with `ExecutionContextRunner` (stale `restore_epoch` jobs rejected with `stale_epoch_job`).
- [ ] `AzGuardPlugin::enforce(true)` and `PackmanFilamentPlugin::enforce(true)` active; unknown `Host` header returns `421 Misdirected Request` (never falls back to Primary Site).
- [ ] `php artisan flex:doctor` returns exit `0` (verifies `public/flex-setup.php` removed, no pending TTL artifacts, config & bindings healthy).

## 6. Upstream Requests Status (`extra/vendors/` Read-Only)

All 4 upstream requests tracked in `plan/platform-architecture/target/specs/upstream-requests/README.md` are **non-blocking** with active host fallbacks:

- [x] `UR-01` (`packman`): host fallback `CoreX\Modules\Contracts\*` + `CoreX\Schema\*`.
- [x] `UR-02` (`azguard`): host fallback `SchemaGroupExecutor` runs `Dedicated` → `Central` → `Tenant` separately.
- [x] `UR-03` (`vaulter`): explicit DI binding for `ClamAvContentScanner` in `core/media`.
- [x] `UR-04` (`commerz`): application-level checks + integration tests in `ConfirmedOrderPlacement`.

## 7. Rollback & Disaster Recovery Runbook (`J01` / `J10`)

- [ ] **Release tag/branch rollback:** revert release tag before publishing artifacts; confirm `git status --porcelain` is empty.
- [ ] **J8-A code rollback (write pause ≤ 120 s):** on readiness probe failure, keep `WriteBarrier` closed, execute `EmergencySwitch` to restore previous signed release pointer, reload FPM/workers, verify orders intact, `restore_epoch` unchanged, `SequenceGuard` floor never lowered, and release barrier after readiness passes.
- [ ] **J8-B PITR recovery (RTO ≤ 30 min):** keep traffic closed → drain writers → run `VerifyRestoredSet` → rotate `restore_epoch` (`e1` → `e2`) on `pg-control` → replay external `RestrictionJournal` + `ReplayTombstonesCommand` (`410 Gone` stays revoked) → reconcile external Store receipts via `GET`-only (0 replayed `POST`s) → reopen traffic **only** after explicit `OperatorApproval`.
