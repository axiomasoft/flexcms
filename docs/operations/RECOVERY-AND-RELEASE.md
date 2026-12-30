# FlexCMS Operations, Recovery, Release & Commerce Playbook

## 1. Two-Cluster Database Topology & Off-DB State

Production deployments separate transactional application state from control/audit state across **two physically distinct PostgreSQL 17 clusters** (verified via `pg_control_system().system_identifier`):

- **`app` cluster:** CMS content, releases, media metadata, forms, store orders, catalog.
- **`control` cluster:** `corex_scope_routes`, `corex_scope_tickets`, `corex_provider_observations`, `restore_epoch`, and the external `RestrictionJournal` (revocation ledger that survives `app` PITR restores).
- **Off-DB durable files:**
  - `shared/proofs/topology.json` — pinned `systemIdentifier`, `database`, and `recoveryGroup` for `app` and `control` (`IndependentControlStore` fails closed if `control` aliases `app`).
  - `shared/studio/` — studio customization tree (persists autonomously even after update subscription expires; perpetual `runGrant` is decoupled from `updatesUntil`, with zero PHP encoders on customer VPS).
  - `bootstrap/cache/flex-modules.php` — offline-compiled module manifest.

---

## 2. Code Rollback vs PITR Disaster Recovery

### A. Code Rollback (Write Pause ≤ 120 s)
Used when a newly deployed release fails readiness checks (expand-only migrations guarantee backward compatibility):
1. Keep `WriteBarrier` closed (`503` on mutations).
2. Run `EmergencySwitch` to repoint the active release symlink to the previous verified Ed25519-signed release.
3. Reload `php-fpm` and queue workers.
4. Verify orders remain intact, `restore_epoch` is **unchanged**, and `SequenceGuard` floor is **never** lowered.
5. Reopen `WriteBarrier` once `php artisan flex:doctor` and readiness probes pass.

### B. Physical PITR Recovery (RTO ≤ 30 min)
Used when the `app` PostgreSQL cluster must be restored to an earlier point in time:
1. Close ingress / keep `WriteBarrier` active and drain all writers/workers.
2. Verify restored cluster topology with `VerifyRestoredSet` (checks `topology.json`, `system_identifier`, and WAL continuity — halts on WAL gaps).
3. Rotate `restore_epoch` (`e1 → e2`) on the `control` cluster so in-flight jobs carrying `e1` fail fast with `stale_epoch_job`, and invalidate stale caches, sessions, and leases.
4. Replay the external two-phase `RestrictionJournal` (`intent` + `confirmed`; **confirmed-without-intent halts recovery**) AND run `php artisan corex:media:replay-tombstones` so revoked media and disabled extensions remain blocked (`410 Gone`) after rollback.
5. Reconcile external commerce/payment receipts via **`GET`-only** `VerifyOutcomes` (zero replayed `POST`s; messages exceeding 3 delivery attempts move to `available_at = 'infinity'` / `needs_review`).
6. Reopen traffic **only** after explicit `OperatorApproval`.

---

## 3. Commerce Checkout & Signed Outbox Protocol (`products/store/core`)

- **`ConfirmedCheckout`:** Runs all 6 transactional `T2` checks under `SaleTermsGuard` and persists 6 sticky terminal rejection codes in `cmz_checkout_offers`.
- **Signed Outbox Relay:** Signs outbound payloads with 9-line canonical HMAC using **distinct** `sendSecret` and `replySecret`. On attempt ≥ 2, strictly performs `GET` reconciliation before any retry; after attempt 3, marks `available_at = 'infinity'` for operator review.
- **RF Commerce & 1C CommerceML Migration Invariants:**
  - **Duplicate SKU Quarantine:** Never crash or silently merge duplicate SKUs during 1C import — quarantine collisions into the import loss/quarantine report while continuing valid rows.
  - **Fractional Quantities:** Reject/quarantine fractional stock quantities rather than silently rounding into integer `ReserveLine` inventory units.
  - **Active Reservation Preservation:** Incremental stock updates must preserve unexported active `commerz/inventory` reservations and persist source-scoped incremental cursors (never overwriting historical archive imports).
  - **VAT / Fiscal Reconciliation:** When fiscalizing discounted baskets (e.g. `7/107` or `20/120` VAT), reconcile line-sum VAT rounding deltas against receipt totals before issuing 54-FZ fiscal receipts; keep synthetic-data-only mode until legal FZ-152 / 54-FZ sign-off.

---

## 4. Deterministic 4-Edition Releases

Four offline editions are built deterministically (`make release-check` verifies bit-for-bit identical `tree` and `application.zip` SHA-256 across two independent builds):

| Edition | Commerce | Enterprise Addons | Tenancy | Notes |
|---|:---:|:---:|:---:|---|
| `editions/cms` | 0 | 0 | 0 | Core CMS (`12` `flexcms/*` packages, zero `commerz/*`) |
| `editions/store` | 6 base `commerz/*` | 0 | 0 | CMS + `flexstore/store-core` + `flexstore/cms-bridge` |
| `editions/store-enterprise` | 6 base + 4 addons | `promotions`, `b2b`, `subscriptions`, `stored-value` | 0 | Optional `chat` capability |
| `editions/agency` | 0 (default) | 0 | 0 | CMS + `symfony/yaml` for multi-site agency workflows |
