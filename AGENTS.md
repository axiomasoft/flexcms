# FlexCMS — Architecture, Paradigm & Agent Rules

## Paradigm

FlexCMS is a lean, modular, strictly typed content and application platform built on **PHP 8.5, Laravel 13, Filament 5, Livewire 4, and PostgreSQL 17**.

- **Code-First & Schema-Governed:** Structure, blueprints, blocks, themes, routes, and permissions live in typed, versioned code (`packages/`, `products/`, `studio/`), while PostgreSQL stores editorial content, immutable revisions, atomic releases, settings, and transactional data — never production DDL or ad-hoc per-user database field-visibility graphs.
- **Performance by Default:** Public rendering is stateless Blade SSR with atomic release pointers (`pub_heads`), persistent caching, and direct Nginx media delivery (`0%` PHP-FPM on `/media/p/`). Optional capabilities never degrade baseline throughput or add runtime SQL overhead on single-site deployments.
- **Lean Core, Explicit Contracts:** Every component has a single responsibility, explicit contracts, zero hidden magic, and strict package boundaries. Keep `core/` web-agnostic and minimal; expand capabilities through composable modules and extension registries rather than bloating core services.
- **AI-Agent & Developer Parity:** Every structural, editorial, and operational capability is designed to be introspectable and executable cleanly through code, typed CLI (`--json`), Operations API, and opt-in MCP tools (`2025-11-25`) just as predictably as through the Filament 5 admin panel.
- **Universal Domain Naming:** Naming across code, tests, scripts, and configs must be **domain-based and universal** — never tied to temporary build phases, waves, or migration plans.

## Monorepo Layout

- `core/` (17 packages) — web-agnostic platform foundation (`CoreX\*`): modules, schema, access, operations, tools (MCP), media DAM, panels, workflow, search, notifications, webhooks, scheduler, intl, tenancy, custom-fields, import-export. Zero imports from `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `Studio\*`, or `App\*`.
- `packages/` (12 packages) — CMS vertical (`FlexCMS\*`): `site`, `content`, `blocks`, `render`, `publication`, `media`, `forms`, `extensions`, `trust`, `setup`, `system`, `migrate`. Zero imports from `FlexStore\*`, `Commerz\*`, `FlexChat\*`, or `App\*`.
- `products/` (2 products) — standalone products over `core/`: `store` (`core` has zero `FlexCMS\*` imports + `cms-bridge` + optional addons `promotions`, `b2b`, `subscriptions`, `stored-value`) and `chat` (`FlexChat\*`).
- `bootstrapper/` — zero-dependency Stage-1 installer (`PHP 8.5` + `ext-sodium`, zero Laravel/vendor imports).
- `editions/` — deterministic offline edition builds (`cms`, `store`, `store-enterprise`, `agency`).
- `studio/` — project-level themes, blueprints, and block overrides (`Studio\*`).
- `extra/vendors/` — **read-only** vendored snapshots of ecosystem packages (`azguard`, `chatom`, `commerz`, `packman`, `tenant`, `themeply`, `vaulter`).

## Standard Package Anatomy

Every package in `packages/*` and `products/*` follows one predictable layout so any developer or agent can navigate it at a glance:

```text
<package>/
├── composer.json              # PSR-4 autoload + extra.packman.module + extra.laravel.providers
├── database/migrations/       # Explicitly registered via Packman SchemaSetProvider (never loadMigrationsFrom)
├── resources/views/           # Blade templates (never placed under src/ or root views/)
├── blocks/                    # Optional declarative blocks (BlockName/{Definition.php,views/*.blade.php})
└── src/
    ├── <Name>Module.php       # Packman ModuleDefinition (NAME, TABLE_PREFIX, facets)
    ├── <Name>ServiceProvider.php
    ├── Contracts/             # Public interfaces & extension ports
    ├── Data/                  # Readonly DTOs & value objects
    ├── Enums/                 # Backed enums
    ├── Errors/                # Domain exceptions & RFC 9457 ProblemDefinitions
    ├── Operations/            # CoreX Operations & opt-in #[McpExposure] handlers
    ├── Filament/              # PanelContribution, Resources, Pages
    ├── Http/                  # Invokable / controller routes (closure-free for route:cache)
    ├── Console/               # Artisan commands (support --json where applicable)
    └── Internal/              # Package-private implementation (forbidden to import cross-package)
```

## Ecosystem Vendors (`extra/vendors/*`)

Packages in `extra/vendors/*` have independent upstream repositories under `axiomasoft/<vendor>`. They are vendored as SHA-256-verified read-only snapshots to keep builds self-contained, deterministic, and offline-reproducible.

- **Never edit `extra/vendors/*` directly inside `flexcms`.**
- Submit universal fixes/features as PRs in the upstream repository, pin the merged commit in `extra/manifest.json`, and sync via `composer vendor:sync` + `composer vendor:verify`.
- Keep upstream libraries strictly universal — never leak CMS-specific concepts into ecosystem packages.

## Key Engineering Invariants & Documentation

- **Architecture & Ubiquitous Language:** [docs/architecture/OVERVIEW.md](docs/architecture/OVERVIEW.md)
- **Security, Data Ownership & Forbidden Antipatterns:** [docs/architecture/INVARIANTS-AND-SECURITY.md](docs/architecture/INVARIANTS-AND-SECURITY.md)
- **Recovery, Release & Commerce Playbook:** [docs/operations/RECOVERY-AND-RELEASE.md](docs/operations/RECOVERY-AND-RELEASE.md)
- **Release Checklist:** [docs/release-checklist.md](docs/release-checklist.md)

Critical non-negotiable rules (enforced by AST tests in `tests/Arch/*`):
1. Never call `env()` outside `config/*.php`, never call `loadMigrationsFrom()`, and never run DDL in web requests.
2. Never register closure routes in service providers (`php artisan route:cache` must always pass).
3. Never weaken `AzGuardPlugin::enforce(true)`, `PackmanFilamentPlugin::enforce(true)`, site scoping, or `AiAgentPolicyGuard`.
4. Never use `@island` around Livewire modals/inspectors or enable `ffi.enable=true` in public `php-fpm`.
5. Respect single-writer table ownership and `SchemaGroupExecutor` scope order (`Dedicated('control') → Central → Tenant`).

## Quality & Verification

- Run all PHP/Composer/QA/PostgreSQL commands inside the pinned Docker image (`flexcms-t01:p1`, PHP 8.5) via `scripts/run-qa.sh` (`vendor-verify`, `qa`, `pg`, `exec`).
- Never weaken PHPStan Level 8 (`strict-rules` + Larastan), Pint, Rector, `composer deps`, Blade QA, or architectural AST guards (`tests/Arch/*`).
- Keep `extra/vendors/*` SHA-256 clean and all domain boundaries enforced.
