# FlexCMS engineering

Build a lean, code-first platform. PHP 8.5, Laravel 13, Filament 5, Livewire 4, PostgreSQL 17.
Keep public Blade SSR stateless and ordinary pages usable without JavaScript. An absent capability must cost no SQL or assets.
Keep contracts explicit, changes small, names domain-based, source comments in English and team guides in Russian.

## Find the owner first

1. Check Git status and worktrees. Preserve other people's changes. For concurrent editing use separate worktrees.
2. With a root `.codegraph/`, use CodeGraph explore **before** text search or source reads. Without an index skip it. Verify the current implementation and dynamic registrations before removal.
3. Run `tools/bin/ctx rules <path>` and read each listed file before editing. Nested instructions may not load from the root. Use `tools/bin/ctx locate <symbol-or-table>`, `package <name>`, `dependencies <name>`, `impact <symbol>`, `tests <name>` with optional `--json --limit 8`.
4. Routes live in package Http directories and provider registrations. There is no root routes directory. Read the [package card](docs/packages/README.md), relevant [task guide](docs/development/README.md) and [agent workflow](docs/agents/README.md). Check version-dependent APIs with Context7. [Decisions](docs/decisions/README.md) record trade-offs. Historical plans do not override current contracts.

## Boundaries

- `core/*` (foundation, platform) cannot import CMS, Studio, App or other products. `packages/*` (cms) cannot import App or external products. Never import another package's Internal namespace. Keep optional integration at composition time. `studio/` owns themes, blueprints and overrides. `bootstrapper/` has no Laravel/vendor imports. `editions/` owns offline deliveries.
- Use Composer PSR-4, Packman ModuleDefinition and facets for discovery. A package is a distribution unit. A module owns its tables. Components own no tables and issue no SQL mutations. Use typed config sections, readonly settings, strict PHP types, validated input at boundaries and explicit constructor dependencies. No service locators, legacy shims or speculative abstractions.
- Never edit `extra/vendors/*`. Universal changes go to the corresponding upstream repository first. Pin the accepted SHA in `extra/manifest.json`, then use `scripts/run-qa.sh exec composer vendor:sync` and `scripts/run-qa.sh vendor-verify`. Explain dependency costs, update affected locks and check consumers.
- Resolve App before Site. Preserve tenant, appId, scope and restore epoch in ExecutionContext. Unknown hosts fail closed. Keep AzGuardPlugin and PackmanFilamentPlugin enforcement, AiAgentPolicyGuard, transaction-time authorization and site isolation. OperationBus inside an existing transaction requires the explicit local-only exception. Keep REST and MCP exposure opt-in.
- Use registered SchemaSetProvider migrations in Dedicated(control) → Central → Tenant order. No web DDL, loadMigrationsFrom, closure routes, env() outside config/*.php, FFI in public FPM or @island around Livewire inspectors and modals.
- Review [security invariants](docs/architecture/INVARIANTS-AND-SECURITY.md), [design](docs/conventions/design.md) and [recovery](docs/operations/RECOVERY-AND-RELEASE.md) for cross-cutting changes.

## Verify

Run all PHP, Composer, QA and PostgreSQL commands via `scripts/run-qa.sh` (image flexcms-t01:p1). Use isolated test data.
Follow the [risk matrix](docs/agents/README.md#приёмка-изменения) on every task.

1. Before editing, state the outcome, owner, consumers, failure effects and proof. Record the base SHA, behavior and relevant costs. Compare deletion, local change and reuse against the same guarantees. Move shared rules to their owner. Core needs independent consumers.
2. Reproduce a defect or test the new contract first. For pure refactoring capture passing behavior and demonstrate a wrong change fails in a disposable copy.
3. After each small change inspect the diff, total cost and dependencies. Test success and denial, replay, boundaries and disabled options as applicable. Fix regressions or withdraw your change alone.
4. Verify integration, compatibility, docs and generated files. Read the whole diff and obtain independent review for substantial work. Repeat affected checks on the final revision.
5. Report the simpler call, API and cost changes, evidence with commands and SHA, gaps, migration and rollback. A missing required check blocks readiness.
Keep PHPStan level 8 with strict rules and Larastan, Pint, Rector, dependencies, Blade and architecture guards intact.

```sh
scripts/run-qa.sh exec vendor/bin/phpunit tests/Arch
scripts/run-qa.sh pg tests/Feature/PublicationRaceTest.php
scripts/run-qa.sh qa
scripts/run-qa.sh pg
scripts/run-qa.sh vendor-verify
```

Update affected [reference material](docs/packages/README.md), verify generated files and use the [release checklist](docs/release-checklist.md). Report exact checks, missing coverage and migration consequences.
