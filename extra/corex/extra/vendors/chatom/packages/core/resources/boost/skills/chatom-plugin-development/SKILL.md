---
name: chatom-plugin-development
description: Build and test chatom plugins — Packman ExtensionPlugin, manifest, registrar contributions, pipeline stages, document nodes, schema components and testkit contract suites. Use when creating or changing a package that extends chatom through Packman ExtensionPlugin and ChatomExtension.
---

# Chatom plugin development

## When to use this skill

Use it when creating or changing a package that extends chatom through `Packman\Plugins\Contracts\Registry\ExtensionPlugin` (and `Chatom\Plugins\Contracts\ChatomExtension` when declaring chatom domain contributions). The full
walkthrough is `docs/advanced/plugins.md`; the example package is `examples/acme-badge`.

## Rules that always hold

- `manifest()`, `register()` and `contribute()` are pure declarations: no I/O, no container lookups, no closures. Every argument is a
  class name, a scalar or a readonly value object, so the plugin graph survives the `chatom:optimize` cache.
- A plugin depends on core, never the reverse, and never writes a table another package owns.
- Import only `#[Packman\Attributes\Api]` and `#[Packman\Attributes\Spi]` types, never an `Internal` namespace.
- The plugin id is dot-separated lowercase kebab-case, such as `acme.badge`. Ids starting with `chatom.` or `core`
  are reserved for classes in the `Chatom\` namespace.
- Composer is the version authority; `Packman\Plugins\Data\Plugin\PluginManifest` carries id, version, dependencies, and optional resource/database metadata.

## Steps

1. Package: `axiomasoft/chatom` and `axiomasoft/packman-plugins` in `require`, `axiomasoft/chatom-testkit` in `require-dev`, your PSR-4 namespace and
   your provider under `extra.laravel.providers`.
2. Provider: in `register()` call `Chatom\Plugins\Plugins::add($this->app, YourPlugin::class)`. Registering after the
   definitions are resolved is refused.
3. Plugin: implement `Packman\Plugins\Contracts\Registry\ExtensionPlugin` (+ composable `Packman\Extensions\Contracts\*` facets such as `WithConfiguration`, `WithSchema`, `WithSlots`, `WithDiagnostics`, `WithCapabilities`) and `Chatom\Plugins\Contracts\ChatomExtension` when registering chatom domain declarations; return a `Packman\Plugins\Data\Plugin\PluginManifest` from `manifest()` and list domain contributions on `Chatom\Plugins\PluginRegistrar` in `contribute()`.
4. Contribute what you need: `node()` for a versioned document node with a codec and upgraders, `schema()` for your
   own tables, `stage()` for a pipeline stage on an existing operation, `operation()` for a new write,
   `eventFamily()`, `routeGroup()`, `config()`, `driver()`, `agent()` and operator tooling.
5. Stages: choose the phase and the effects honestly (a database write belongs in the project phase, an external call
   after commit). Facts on the operation context are typed and write-once. Core authorization, the transaction and
   receipts cannot be removed. A plugin operation needs its own authorize stage and exactly one persist stage, and its
   id starts with the last segment of the plugin id.
6. Schema: released migration steps are immutable; append a new step. Resolve table names through the space and use
   the schema helpers so ids follow the space's id strategy.
7. Nodes: bump the node version when the payload changes and add an upgrader; the chain must cover every past version
   once. Upgraders are pure and deterministic.
8. Check: `php artisan chatom:pipelines message.send`, `php artisan chatom:schema:status`, `php artisan chatom:doctor`
   and `php artisan chatom:about`.

## Errors

A bad plugin fails at boot or in `php artisan chatom:optimize` with every problem at once. Each line starts with a
`PLUGIN_*` code; the table of codes and fixes is in `docs/operations/errors.md`. Disable a broken plugin with
`chatom.plugins.disabled` until it is fixed; data it wrote stays.

## Test

Extend the contract suites of `axiomasoft/chatom-testkit`; see the `chatom-plugin-testing` skill.
