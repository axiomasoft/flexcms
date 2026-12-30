<?php

declare(strict_types=1);

namespace Chatom\Internal\Console;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\DefinitionsReset;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Console\SchemaSyncCommand;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Support\Internal\Values;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Packman\Attributes\Internal;

/**
 * First-run installer for chatom: publishes the config, synchronizes non-default-space
 * migrations, asks for the default primary-key strategy  and
 * persists it to.env idempotently, then optionally runs the migrations. Thin and
 * friendly — every step is a published-artifact or an Artisan call, no schema
 * logic lives here.
 */
#[Internal]
final class InstallCommand extends Command
{
    protected $signature = 'chatom:install {--force : Overwrite published files}';

    protected $description = 'Install chatom: publish config & sync schema, choose the id strategy, run migrations';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(IdStrategySettings $ids, DefinitionsLoader $loader, DefinitionsReset $reset): int
    {
        $this->components->info('Installing chatom.');

        $force = $this->option('force');

        $this->publishTag(tag: 'chatom-config', force: $force);

        $strategy = $this->askIdStrategy($ids);

        try {
            $definitions = $loader->compileWith(['chatom.ids.default' => $strategy]);
            $runner = new SchemaStepRunner($definitions->compiledSchema, $this->laravel->make('db'));

            // Keeping the configured strategy permits preparing an install before the database is available.
            // A changed storage strategy needs the live state check before it can be persisted.
            if ($strategy !== $ids->default->value) {
                foreach ($definitions->compiledSchema->spaces as $space) {
                    $connection = $runner->connection($space);

                    if ($connection->getSchemaBuilder()->hasTable($space->table('space_state'))) {
                        $runner->assertNoDrift($space, $connection);
                    }
                }
            }
        } catch (SchemaStateException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $reset->reset();
        $this->laravel->instance(RuntimeDefinitions::class, $definitions);
        $this->persistIdStrategy(strategy: $strategy);

        $offline = $strategy === $ids->default->value;

        if ($this->syncSchema(offline: $offline) !== self::SUCCESS) {
            return self::FAILURE;
        }

        if ($this->confirm('Run migrations now?', default: true)) {
            // The registry rows of steps applied before the registry existed are added once the database is in use.
            if ($offline && $this->callSilently('chatom:schema:sync') !== self::SUCCESS) {
                return self::FAILURE;
            }

            if ($this->call('migrate') !== self::SUCCESS) {
                return self::FAILURE;
            }
        } else {
            $this->line('Skipped migrations — run <info>php artisan migrate</info> when ready.');
        }

        $this->printNextSteps($definitions->plugins->order);

        return self::SUCCESS;
    }

    /** Writes the migration files; offline, the schema registry (database) is left to the later steps. */
    private function syncSchema(bool $offline): int
    {
        $sync = $this->getApplication()?->find('chatom:schema:sync');

        if ($offline && $sync instanceof SchemaSyncCommand) {
            $sync->withoutRegistry();
        }

        return $this->call('chatom:schema:sync');
    }

    private function publishTag(string $tag, bool $force): void
    {
        $this->callSilently('vendor:publish', array_filter([
            '--tag' => $tag,
            '--force' => $force ? true : null,
        ], static fn (mixed $value): bool => (bool) $value));

        $this->components->task("Published [{$tag}]");
    }

    private function askIdStrategy(IdStrategySettings $ids): string
    {
        $default = $ids->default->value;

        /** @var string $choice */
        $choice = $this->choice(
            'Primary key strategy?',
            ['uuid7', 'ulid', 'bigint'],
            $default,
        );

        $this->components->info("Using the [{$choice}] id strategy by default.");

        return $choice;
    }

    /**
     * Write CHATOM_ID_STRATEGY to .env idempotently: replace an existing line in
     * place, append when absent, and skip when .env is missing. The choice still
     * applies in this process; without .env the consumer must set it in external
     * configuration before the next boot. Explicit config/chatom.php values take precedence.
     */
    private function persistIdStrategy(string $strategy): void
    {
        $path = Values::string(call_user_func([$this->laravel, 'environmentFilePath']));

        if (! $this->files->exists($path)) {
            $this->line("Set <info>CHATOM_ID_STRATEGY={$strategy}</info> in your .env to lock the choice.");

            return;
        }

        $contents = $this->files->get($path);
        $line = "CHATOM_ID_STRATEGY={$strategy}";

        if (preg_match('/^CHATOM_ID_STRATEGY=.*$/m', $contents) === 1) {
            $contents = (string) preg_replace('/^CHATOM_ID_STRATEGY=.*$/m', $line, $contents);
        } else {
            $contents = rtrim($contents, "\n")."\n".$line."\n";
        }

        $this->files->put($path, $contents);

        $this->components->task("Set CHATOM_ID_STRATEGY={$strategy} in .env");
    }

    /**
     * @param  list<string>  $plugins  ids in the compiled plugin graph
     */
    private function printNextSteps(array $plugins): void
    {
        $this->newLine();
        $this->components->info('chatom installed.');
        $this->line('Registered plugins: <info>'.($plugins === [] ? 'none' : implode(', ', $plugins)).'</info>');
        $this->line('Add a feature package with <info>composer require axiomasoft/chatom-<name></info>; an installed package registers itself.');
        $this->line('Next steps:');
        $this->line('  - Embed a domain chat: <info>php artisan chatom:make-space <name> --host=App\\Models\\YourModel</info>');
        $this->line('  - Then register the space and run <info>php artisan chatom:schema:sync --space=<name></info>');
        $this->line('  - After adding a space or a chatom package: <info>php artisan chatom:schema:sync && php artisan migrate</info>');
    }
}
