# FlexCMS Operations, Recovery & Release Playbook

## 1. Two-Cluster Database Topology & Off-DB State

Production deployments separate transactional application state from control/audit state across **two physically distinct PostgreSQL 17 clusters** (verified via `pg_control_system().system_identifier`):

- **`app` cluster:** CMS content, releases, media metadata, SEO revisions, forms, chat, runtime apps, and outbox events.
- **`control` cluster:** `scp_routes`, `scp_tickets`, `scp_provider_observations`, `restore_epoch`, and the external `RestrictionJournal` (revocation ledger that survives `app` PITR restores).
- **Off-DB durable files:**
  - `shared/proofs/topology.json` — pinned `systemIdentifier`, `database`, and `recoveryGroup` for `app` and `control` (`IndependentControlStore` fails closed if `control` aliases `app`).
  - `shared/studio/` — studio customization tree (persists autonomously even after update subscription expires; perpetual `runGrant` is decoupled from `updatesUntil`, with zero PHP encoders on customer VPS).
  - `bootstrap/cache/flex-modules.php` — offline-compiled module manifest.
  - `bootstrap/cache/flex-topology.php` — global `RuntimeTopology` and compiled `OperationBus` route table.
  - `bootstrap/cache/flex-admin-assets.php` — compiled AdminKit asset manifest with SRI digests.

---

## 2. Code Rollback vs PITR Disaster Recovery

### A. Code Rollback (Write Pause ≤ 120 s)
Confirm that the target reader understands every persisted release format before reverting code. An additive SQL migration alone cannot establish compatibility.

**Publication manifest rollout.** Pause publication, drain the previous workers and update every HTTP, CLI and queue reader before enabling writers that emit `sharedDocumentIds`. Verify a historical release and its hash. The current reader preserves the canonical bytes of releases without this field. Once a new manifest has been persisted, an older reader will omit the field when computing the digest and reject it. Keep a rollback build with the current reader or deploy a forward correction. Never rewrite a release or its stored hash to permit a downgrade.

For a compatible rollback, proceed as follows.
1. Keep `WriteBarrier` closed (`503` on mutations).
2. Run `EmergencySwitch` to repoint the active release symlink to the previous verified Ed25519-signed release.
3. Reload `php-fpm` and queue workers.
4. Verify domain records remain intact, `restore_epoch` is **unchanged**, and `SequenceGuard` floor is **never** lowered.
5. Reopen `WriteBarrier` once `php artisan flex:doctor` and readiness probes pass.

### B. Physical PITR Recovery (RTO ≤ 30 min)
Used when the `app` PostgreSQL cluster must be restored to an earlier point in time:
1. Close ingress / keep `WriteBarrier` active and drain all writers/workers.
2. Verify restored cluster topology with `VerifyRestoredSet` (checks `topology.json`, `system_identifier`, and WAL continuity — halts on WAL gaps).
3. Rotate `restore_epoch` (`e1 → e2`) on the `control` cluster so in-flight jobs carrying `e1` fail fast with `stale_epoch_job`, and invalidate stale caches, sessions, and leases.
4. Replay the external two-phase `RestrictionJournal` (`intent` + `confirmed`; **confirmed-without-intent halts recovery**) AND run `php artisan flex:media:replay-tombstones` so revoked media and disabled extensions remain blocked (`410 Gone`) after rollback.
5. Reconcile external outbound receipts via **`GET`-only** `VerifyOutcomes` (zero replayed `POST`s; messages exceeding 3 delivery attempts move to `available_at = 'infinity'` / `needs_review`).
6. Reopen traffic **only** after explicit `OperatorApproval`.

---

## 3. Outbox & Wire Delivery Protocol (`core/outbox` + `core/wire`)

- **`ClassicOutboxDriver` (`classic` / `modular-box`):** stores events in `sys_outbox_events` with ordered stream delivery, lease expiration/reaping, after-`COMMIT` wakeup hints, and consumer deduplication via `sys_outbox_receipts`.
- **`PartitionedPgOutboxDriver` (`distributed` / `modular-box`):** daily partitioned tables, DirtySet fan-out, `FencedConsumer`, `WorkerLeaseManager`, and `IntentWorker` for crash-safe remote effects.
- **`WireCommandStore` (`core/wire`):** portable PostgreSQL 17+ SQL idempotency ledger with non-blocking `pg_try_advisory_xact_lock`, InitPlan RLS, RFC 8785 JCS canonicalization, and advisory-locked `purge()`.

---

## 4. Deterministic 3-Edition Releases & Signed `platform-dist`

Three offline editions are maintained inside this repository (optional external products and adapters live in separate Composer repositories):

| Edition | License | SaaS Tenancy | External Products | Notes |
|---|:---:|:---:|:---:|---|
| `editions/platform-core` | `MIT` | 0 (`tenant-laravel` only for contracts) | 0 | Foundation/platform subset for downstream consumers |
| `editions/cms` | `proprietary` | 0 | 0 | Core CMS + built-in `seo`, `forms`, `bundle` |
| `editions/agency` | `proprietary` | 0 | 0 | Core CMS + `symfony/yaml` for multi-site agency workflows |

Signed distribution bundles are built hermetically from `git archive <commit>` and verified offline:
1. Build (unsigned determinism check): `php tools/release/build-platform-dist.php --source-commit=HEAD --mode=build --output=<dir>`
2. Sign & build (`ECO_SIGNING_KEY` / `trust/keys.json`): `php tools/release/build-platform-dist.php --source-commit=HEAD`
3. Verify: `php tools/release/verify-platform-dist.php --dir build/platform-dist --profile=pipeline`
