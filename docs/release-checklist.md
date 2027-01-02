# FlexCMS Production Release & Operations Checklist

All verification commands run inside the pinned runtime `flexcms-t01:p1` (`PHP 8.5`) via `scripts/run-qa.sh`.

Перед допуском сверьте [доказательства для последнего SHA](agents/README.md#приёмка-изменения), весь diff от фактической цели и исключения из анализа. Любой пропуск обязательной проверки блокирует допуск. Сравните два независимых результата `build-editions.php` через `tools/release/compare-editions.php` для всех трёх изданий.

## 1. Pre-Release CI Gates (All Required Exit 0)

- [ ] **Read-only vendors verified:** `scripts/run-qa.sh vendor-verify` passes SHA-256 checks for all 6 base vendors (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`, `themeply`).
- [ ] **Full QA pipeline:** `scripts/run-qa.sh qa` passes Pint, Rector dry-run, PHPStan Level 8 (`strict-rules` + Larastan), `composer-dependency-analyser`, Blade QA, theme tokens, unit, arch, templates, and CI workflow pin checks.
- [ ] **PostgreSQL 17 integration & acceptance:** `scripts/run-qa.sh pg` passes all database-backed suites (`filament`, `feature-cms`, `feature-studio`, `feature-chat`, `acceptance-journeys`, `performance`) plus `tests/Acceptance/EcosystemUnificationAcceptanceTest.php`.
- [ ] **Signed `platform-dist` verification:** `php tools/release/build-platform-dist.php --source-commit=HEAD` produces byte-identical unsigned builds across two runs, and `php tools/release/verify-platform-dist.php --dir build/platform-dist --profile=pipeline` exits `0`.
- [ ] **Route & module cache verification:** `php artisan flex:modules:compile` (offline, zero DB) and `php artisan route:cache` both exit `0`.
- [ ] **Built-in modules present:** `packages/seo`, `packages/chat`, and `packages/bundle` exist; `extra/vendors/` contains exactly the 6 base vendors.
- [ ] **Architectural guards clean:** All AST tests in `tests/Arch/*` pass with zero extra allowlists and zero skipped tests (`ZeroArchAllowlistTest`, `PackageDependencyArchTest`, `EditionIsolationTest`, `ZeroLegacyDirectoriesTest`, `Psr4UniquenessArchTest`).

## 2. Editions Isolation Matrix

| Edition | `flexcms/tenancy` | External Products / Addons | `examples/*` | `dev` packages | Extra |
|---|:---:|:---:|:---:|:---:|---|
| `editions/platform-core` | 0 | 0 | 0 | 0 | MIT-only `foundation`/`platform` subset (zero `cms`-layer packages) |
| `editions/cms` | 0 | 0 | 0 | 0 | Core CMS + `flexcms/bundle`, `flexcms/seo`, `flexcms/forms` |
| `editions/agency` | 0 | 0 | 0 | 0 | Core CMS + `symfony/yaml` |

## 3. Media/DAM & Web Server Security (`docs/deploy/nginx-media.conf`)

- [ ] Отзываемые `/media/placement/` и `/media/preview/` всегда проходят приложение без кеширования CDN. До переключения удалены открытые копии и очищен CDN. Публичные правила ниже применимы только к неотзываемым объектам.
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
- [ ] `bootstrap/cache/flex-topology.php` compiled with zero closures; `#[AllowInTransaction]` verified local-only across all profiles.
- [ ] `bootstrap/cache/flex-admin-assets.php` compiled with SRI digests for `renderHook(HEAD_END)` CSP-nonce injection.
- [ ] Queue workers running for: media derivative transforms, 5-stage media GC, outbox relay (`ClassicOutboxDriver` / `PartitionedPgOutboxDriver`), scheduled publishing, forms retention pruning, search indexing, and async import jobs.
- [ ] Single host cron entry `* * * * * php artisan schedule:run` active (multi-tenant deployments must iterate each trusted tenant connection explicitly). Background commands by owner:

| Command | Mode | Owner / Config |
|---|---|---|
| `flex:events:work --once` | Scheduled (`* * * * *`, `withoutOverlapping`) | `core/foundation` (`ConsoleRegistrar`) |
| `flex:approvals:expire` | Scheduled (`*/5 * * * *`, `withoutOverlapping`) | `core/workflow` (`WorkflowServiceProvider`) |
| `flex:scheduler:sweep` | Scheduled (`* * * * *`, `withoutOverlapping`) | `core/scheduler` (`flex-scheduler.sweep_cron`; `null` disables when external cron is used) |
| `flex:media:sweep` | Scheduled (`*/5 * * * *`, `withoutOverlapping`) | `core/dam` (`flex-media.sweep_cron`; `null` disables when external cron is used) |
| `flex:notifications:sweep`, `flex:workflow:sweep`, `flex:webhooks:deliver`, `flex:custom-fields:work`, `flex:operations:bulk-work`, `flex:tenancy:wakeup-root-sweep` | Optional worker / external cron when capability is enabled | Respective package owner |
| `flex:search:work {entity} {generation}` | On-demand only (requires explicit arguments, never blind cron) | `core/search` |
| `flex:audit:prune`, `flex:messaging:prune`, `flex:messaging:prune-pubsub`, `flex:notifications:prune`, `flex:operations:prune`, `flex:webhooks:prune` | Optional retention cron by policy | Respective package owner |
- [ ] `AzGuardPlugin::enforce(true)` and `PackmanFilamentPlugin::enforce(true)` active; unknown `Host` header or mismatched `app_id` returns `421 Misdirected Request`.
- [ ] `php artisan flex:doctor` returns exit `0` and `php artisan flex:theme:audit --strict` reports zero unverified override drift.

## 6. Rollback & Disaster Recovery

See full operational runbooks in [docs/operations/RECOVERY-AND-RELEASE.md](operations/RECOVERY-AND-RELEASE.md):
- [ ] **Code rollback (write pause ≤ 120 s):** keep `WriteBarrier` closed → `EmergencySwitch` → reload FPM/workers → verify records intact & `restore_epoch`/`SequenceGuard` unchanged → reopen barrier.
- [ ] До первой записи исключите смешанных писателей, обновите совместимых читателей, выполните переходы #50–55 по руководству, пересоберите реестры и маршруты, перезапустите процессы. Проверьте ожидаемые отказы и сверку неизвестных результатов. Одной смены бинарников недостаточно.
- [ ] **После PITR допуск заблокирован**, пока независимый источник не докажет полноту запретов. Закройте трафик вне приложения, в том числе прямые GET. Проверьте набор, привязку и смену эпохи даже после обрыва между ними. Сверьте историю размещений, оригиналов и preview по исходным эпохам и фактические отказы, затем outbox и явное решение оператора. Одного курсора, нулевых счётчиков или закрытого control недостаточно.
