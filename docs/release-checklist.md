# FlexCMS Production Release & Operations Checklist

All verification commands run inside the pinned runtime `flexcms-t01:p1` (`PHP 8.5`) via `scripts/run-qa.sh`.

## 1. Pre-Release CI Gates (All Required Exit 0)

- [ ] **Read-only vendors verified:** `scripts/run-qa.sh vendor-verify` passes SHA-256 checks for all 7 vendors (`packman`, `azguard`, `vaulter`, `tenant`, `commerz`, `chatom`, `themeply`).
- [ ] **Full QA pipeline:** `scripts/run-qa.sh qa` passes Pint, Rector dry-run, PHPStan Level 8 (`strict-rules` + Larastan), `composer-dependency-analyser`, Blade QA, theme tokens, unit, arch, templates, and CI workflow pin checks.
- [ ] **PostgreSQL 17 integration & acceptance:** `scripts/run-qa.sh pg` passes all database-backed suites (`filament`, `feature-cms`, `feature-studio`, `feature-chat`, `feature-store`, `acceptance-journeys`, `performance`).
- [ ] **Route & module cache verification:** `php artisan flex:modules:compile` (offline, zero DB) and `php artisan route:cache` both exit `0`.
- [ ] **4-edition deterministic offline build:** `scripts/run-qa.sh exec make release-check` confirms two independent offline builds produce bit-for-bit identical `tree` and `application.zip` SHA-256 digests across `cms`, `store`, `store-enterprise`, and `agency`.
- [ ] **Architectural guards clean:** All AST tests in `tests/Arch/*` pass with zero extra allowlists and zero skipped tests.

## 2. Editions Isolation Matrix

| Edition | `flexcms/tenancy` | `commerz/*` | `examples/*` | `dev` packages | Extra |
|---|:---:|:---:|:---:|:---:|---|
| `editions/cms` | 0 | 0 | 0 | 0 | Base 12 `flexcms/*` packages |
| `editions/store` | 0 | 6 base | 0 | 0 | Base + `flexstore/{store-core,cms-bridge}` |
| `editions/store-enterprise` | 0 | 6 base + 4 addons | 0 | 0 | + `promotions`, `b2b`, `subscriptions`, `stored-value` |
| `editions/agency` | 0 (default) | 0 (default) | 0 | 0 | Base + `symfony/yaml` |

## 3. Media/DAM & Web Server Security (`docs/deploy/nginx-media.conf`)

- [ ] `/media/p/` served directly by Nginx with `0%` PHP-FPM, `Cache-Control: public, max-age=31536000, immutable`, `X-Content-Type-Options: nosniff`, and SVG sandbox CSP.
- [ ] `/files/` served directly by Nginx with **no** `immutable` header (`max-age=3600, must-revalidate`).
- [ ] `/media/s/` and `/media/x/` routed through PHP (`AzGuard` + site scope + `med_tombstones` check) and streamed via `X-Accel-Redirect` to internal `/_internal_media/` with `proxy_cache_bypass 1` and `private, no-store`.
- [ ] Public `php-fpm` pool explicitly sets `php_admin_value[ffi.enable] = false`. Image processing via `libvips` FFI is restricted to isolated CLI queue workers only.
- [ ] SVG upload sanitization (`SvgSanitizer`) blocks `<!DOCTYPE`, `<!ENTITY>`, scripts, and `CVE-2026-107380` vectors.

## 4. Database Topology & Schema Governance (`PostgreSQL 17`)

- [ ] Independent PostgreSQL 17 clusters deployed for `app` and `control` (distinct `pg_control_system().system_identifier`).
- [ ] `topology.json` configured with verified `systemIdentifier`, `database`, and `recoveryGroup`; `IndependentControlStore` rejects aliased clusters.
- [ ] `SchemaGroupExecutor` applies schema sets strictly by scope order: `Dedicated` → `Central` → `Tenant`.
- [ ] Continuous WAL archiving and tested base backups enabled on both `app` and `control` clusters (PITR target RTO ≤ 30 min).
- [ ] Runtime `loadMigrationsFrom()` and web-request DDL are forbidden (`NoAutoMigrationsArchTest`).

## 5. Runtime, Workers & Security

- [ ] `php artisan flex:modules:compile` executed offline during build (zero DB access, zero `Closure` instances).
- [ ] Queue workers running for: media derivative transforms, 5-stage media GC, signed outbox relay, scheduled publishing, forms retention pruning, search indexing, and async import jobs.
- [ ] Octane / persistent workers wrap every request and job with `ExecutionContextRunner` (stale `restore_epoch` jobs rejected with `stale_epoch_job`).
- [ ] `AzGuardPlugin::enforce(true)` and `PackmanFilamentPlugin::enforce(true)` active; unknown `Host` header returns `421 Misdirected Request`.
- [ ] `php artisan flex:doctor` returns exit `0` and `php artisan flex:theme:audit --strict` reports zero unverified override drift.

## 6. Rollback & Disaster Recovery

See full operational runbooks in [docs/operations/RECOVERY-AND-RELEASE.md](operations/RECOVERY-AND-RELEASE.md):
- [ ] **Code rollback (write pause ≤ 120 s):** keep `WriteBarrier` closed → `EmergencySwitch` → reload FPM/workers → verify orders intact & `restore_epoch`/`SequenceGuard` unchanged → reopen barrier.
- [ ] **PITR recovery (RTO ≤ 30 min):** keep traffic closed → drain writers → `VerifyRestoredSet` → rotate `restore_epoch` on `control` → replay external `RestrictionJournal` + `corex:media:replay-tombstones` → `GET`-only outbox reconciliation → reopen only after explicit `OperatorApproval`.
