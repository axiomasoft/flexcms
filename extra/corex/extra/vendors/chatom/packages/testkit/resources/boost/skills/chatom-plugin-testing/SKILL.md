---
name: chatom-plugin-testing
description: Test a chatom plugin with the testkit contract suites — plugin, node, stage, operation, handler and projection — and the PHP and JavaScript helpers. Use when writing or fixing tests for a package that extends chatom.
---

# Chatom plugin testing

## When to use this skill

Use it when writing tests for a plugin, node, stage or bot. The full guide is `docs/advanced/testing-plugins.md`;
the example tests live in `examples/acme-badge/tests`.

## Install

`composer require --dev axiomasoft/chatom-testkit` and, for renderers, `npm install --save-dev @axiomasoft/chatom-testkit`.

## Base class

Every suite extends `Chatom\Testkit\PackageTestCase`, which boots an Orchestra application with an in-memory SQLite
`testing` connection. Return the providers to boot from `chatomProviders()`; the testkit installs no feature package
for you. Destructive work on PostgreSQL or MySQL happens only after the disposable-database guard passes.

## Choose the suite

- Every plugin: extend `Chatom\Testkit\Contracts\PluginContractTestCase` and return the plugin class from `plugin()`.
  It compiles the graph, runs `chatom:optimize`, and migrates and rolls back two prefixed spaces.
- Every document node: `Chatom\Testkit\Contracts\NodeContractTestCase` with `definition()`, `validPayloads()`,
  `invalidPayloads()` (with the exact rejection reason) and `upgradeCases()` covering every past version.
- A pipeline stage: `Chatom\Testkit\Contracts\StageContractTestCase` with `stage()`, `context()` and `expectedFact()`.
- A plugin operation or a stage on the send path: `Chatom\Testkit\Contracts\OperationContractTestCase`. List
  everything that must not change when an outsider calls it in `effects()`.
- An interactive node action: `Chatom\Testkit\Contracts\HandlerContractTestCase`. A per-viewer projection:
  `Chatom\Testkit\Contracts\ProjectionContractTestCase`.
- A bot: extend `Chatom\Testkit\Scenarios\AgentScenario`.

## Rules

- Prove failure paths with an authenticated outsider, not only an allowed viewer.
- Use an isolated test database and `RefreshDatabase` for fixtures; never point a test at a shared database.
- Helpers such as `Chatom\Testkit\PipelineTesting` and `Chatom\Testkit\DriverTesting` are for tests only.
- Keep `resources/contracts/nodes.json` in step with the PHP node definition and check it from JavaScript with `nodeVersionMatches`.

## Run

`composer test` in the plugin package, and `pnpm --filter <package> test` for the renderer.
