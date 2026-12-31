## Chatom

Chatom is a headless chat engine for Laravel: channels, members, messages, reactions, pins and read state behind a
transport-agnostic PHP core. It owns no users table; your models can be chat actors by implementing
`Chatom\Actors\Contracts\Actor`. HTTP, realtime and the TypeScript clients are layers on top of the same core.

### Packages

- `axiomasoft/chatom` is the core engine and the only required package.
- `attachments`, `webhooks`, `poll`, `voice-message` and `forum` are packages: install one with Composer and it registers;
  list its plugin id (`chatom.poll`, …) in `chatom.plugins.disabled` to switch it off.
  `axiomasoft/chatom-full` installs the engine.
- `axiomasoft/chatom-testkit` (dev only) holds the contract suites for plugin authors.

### Conventions

- Call chatom through the `Chatom\Facades\Chatom` facade or the contracts it resolves. Never import a class from an
  `Internal` namespace; only `#[Api]` and `#[Spi]` types are public and versioned.
- Identify actors with `Chatom\Actors\Data\ActorRef`; pass typed commands such as
  `Chatom\Messages\Data\SendMessage` instead of arrays.
- Every write is an operation that runs a pipeline of stages inside one transaction with an idempotency receipt.
  Add behavior by contributing a stage from a plugin, not by editing core or listening for model events.
- Data is partitioned by space. Use the default space unless the application declares more, and resolve table names
  through the space, never by hard-coding them.
- A package never writes a table another package owns. Extend through plugins, drivers and schema components.
- Configuration lives in `config/chatom.php`. After changing config or plugins, run `php artisan chatom:optimize`
  again when definitions are cached.

### Commands

- `php artisan chatom:install` publishes the config, picks the primary-key strategy and runs the migrations.
- `php artisan chatom:about` shows installed packages, plugins, spaces and cache status.
- `php artisan chatom:doctor` is the read-only health report; `php artisan chatom:schema:doctor` compares the schema.
- `php artisan chatom:pipelines <operation>` prints the compiled stage order of an operation.

### Documentation

Start at `docs/getting-started/quick-start.md` for the API, `docs/advanced/plugins.md` to write a plugin,
`docs/advanced/testing-plugins.md` to test one and `docs/operations/errors.md` for compile-time errors.
