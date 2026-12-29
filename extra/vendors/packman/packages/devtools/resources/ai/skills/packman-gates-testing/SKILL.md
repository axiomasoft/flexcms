---
name: packman-gates-testing
description: Run Packman's 16 quality gates, PHPStan level max, Pint, Rector, SQLite/PostgreSQL test suites, and subtree/contract verifications.
---

# Packman Quality Gates & Testing Verification

## Mandatory Verification Sequence

Execute through `./bin/php85` after code or contract edits:

```bash
./bin/php85 bin/packman php-api --write
./bin/php85 bin/packman error-codes --write
./bin/php85 bin/packman config-schema --write
./bin/php85 bin/packman ai:sync
./bin/php85 composer refactor:check
./bin/php85 composer lint:check
./bin/php85 composer analyse
./bin/php85 composer gate
./bin/php85 composer php-api
./bin/php85 composer error-codes
./bin/php85 composer config-schema
./bin/php85 composer ai:sync
./bin/php85 composer test
./bin/php85 composer test:pg
```

## Rules for Tests & Fixtures

- Extend `Packman\Testkit\PackageTestCase` for Laravel package suites and reuse `PluginContractTests` / `ModuleContractTests` / `AssertsRegisteredErrors`.
- Keep PostgreSQL tests guarded by `TestDatabaseGuard` (`PGSQL_DATABASE` ending in `_test` and `PACKMAN_TEST_DESTRUCTIVE_OPT_IN=1`).
- Ensure `QualityCeilingGuard` stays clean: zero `eval()`, `dd()`, `dump()`, `var_dump()`, `extract()`, `compact()`, or inline `@phpstan-ignore` in production `src/`.
- Verify zero downstream product/platform identifier leaks across `packages/`, `schemas/`, `ai/`, `bin/`, `tests/`, `fixtures/`, `docs/architecture/`, and `docs/reference/`.
