# FlexCMS — Architecture & Agent Rules

## Philosophy

FlexCMS is a clean, modular, strictly typed platform built on **PHP 8.5, Laravel 13, Filament 5, Livewire 4, and PostgreSQL 17**.
Every component has a single responsibility, explicit contracts, and zero hidden magic. Naming across code, tests, and configs must be **domain-based and universal** — never tied to temporary build phases, waves, or migration plans.

## Monorepo Layout

- `core/` (17 packages) — platform foundation: modules, schema, access, operations, tools (MCP), media DAM, panels, workflow, search, notifications, webhooks, scheduler, intl, tenancy, custom-fields, import-export.
- `packages/` (12 packages) — CMS vertical: `site`, `content`, `blocks`, `render`, `publication`, `media`, `forms`, `extensions`, `trust`, `setup`, `system`, `migrate`.
- `products/` (2 products) — standalone products built on top of `core/`: `store` (`core` has zero `FlexCMS\*` dependencies + `cms-bridge` + optional addons) and `chat`.
- `bootstrapper/` — zero-dependency Stage-1 installer/bootstrapper.
- `editions/` — deterministic offline edition builds (`cms`, `store`, `store-enterprise`, `agency`).
- `studio/` — theme & block customization layer.
- `extra/vendors/` — **read-only** vendored snapshots of ecosystem packages (`azguard`, `chatom`, `commerz`, `packman`, `tenant`, `themeply`, `vaulter`).

## Ecosystem Vendors (`extra/vendors/*`)

Packages in `extra/vendors/*` have their own independent upstream repositories (`/home/vostrikov/projects/packages/<vendor>`). They are vendored into this monorepo as verified read-only snapshots to keep builds self-contained, deterministic, and monolithic for deployment.

- **Never edit `extra/vendors/*` directly inside `flexcms`.**
- Fix bugs or add universal features in the upstream repository, release/pin the new SHA in `extra/manifest.json`, and sync via `composer vendor:sync` + `composer vendor:verify`.
- Keep upstream packages strictly universal — never leak CMS-specific concepts into ecosystem libraries.

## Quality & Verification

- Run all PHP/Composer/QA/PG commands inside the pinned Docker image (`flexcms-t01:p1`, PHP 8.5.13) via `plan/supervisor-kit/vnext-run-qa.sh` (`vendor-verify`, `qa`, `pg`).
- Never weaken PHPStan Level 8, Pint, Rector, `composer deps`, or architectural AST guards (`tests/Arch/*`).
- Keep `extra/vendors/*` SHA-256 clean and all domain boundaries enforced.
