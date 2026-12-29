<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Enums\MigrationFileStatus;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Writes missing thin migrations of every space, including external default-space components (never overwrites).
 * Prints a summary by default; conflicts and, with --check, missing files are listed because they need action.
 * Written files are listed only with -v. --json prints the full per-file report. Unless --check, it also adds the schema
 * registry rows of steps that are in the migrations journal but were applied before the registry existed; that is the
 * only part that reads the database, and the installer defers it with withoutRegistry() while it prepares offline.
 */
#[Internal]
final class SchemaSyncCommand extends Command
{
    protected $signature = 'chatom:schema:sync
        {--space= : Only this space}
        {--check : Report missing files without writing them}
        {--json : Print the per-file report as JSON}';

    protected $description = 'Write the chatom migration files of every space into the application';

    private bool $registry = true;

    /** The next run writes files only and leaves the schema registry, and so the database, untouched. */
    public function withoutRegistry(): void
    {
        $this->registry = false;
    }

    public function handle(CompiledSchema $schema, SchemaMigrationFiles $files, MigrationJournal $journal, SchemaPaths $paths, Migrator $migrator, SchemaStepRunner $runner): int
    {
        $space = $this->option('space');
        $check = $this->option('check');
        $registry = $this->registry;
        $this->registry = true;
        $report = $files->sync($schema, $paths->spaceMigrations, $journal->files(), $check, is_string($space) ? $space : null);

        $byStatus = array_fill_keys(array_map(static fn (MigrationFileStatus $status): string => $status->value, MigrationFileStatus::cases()), []);

        foreach ($report as $row) {
            $byStatus[$row['status']->value][] = $row['path'];
        }

        if (! $check && is_dir($paths->spaceMigrations)) {
            $migrator->path($paths->spaceMigrations);
        }

        if (! $check && $registry) {
            $runner->reconcileRegistry($journal->ran(), is_string($space) ? $space : null);
        }

        $failed = $byStatus[MigrationFileStatus::Conflict->value] !== [] || $byStatus[MigrationFileStatus::WouldWrite->value] !== [];

        if ($this->option('json')) {
            $this->line(json_encode([
                'ok' => ! $failed,
                'counts' => array_map(count(...), $byStatus),
                'files' => array_map(static fn (array $row): array => [...$row, 'status' => $row['status']->value], $report),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $this->printSummary($byStatus, $check);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param  array<string, list<string>>  $byStatus  status value => file paths */
    private function printSummary(array $byStatus, bool $check): void
    {
        $present = count($byStatus[MigrationFileStatus::Present->value]);
        $written = $byStatus[MigrationFileStatus::Written->value];
        $missing = $byStatus[MigrationFileStatus::WouldWrite->value];
        $conflicts = $byStatus[MigrationFileStatus::Conflict->value];

        if ($this->output->isVerbose()) {
            foreach ($written as $path) {
                $this->components->twoColumnDetail('Wrote', $path);
            }
        }

        foreach ($missing as $path) {
            $this->components->twoColumnDetail('Missing', $path);
        }

        foreach ($conflicts as $path) {
            $this->components->twoColumnDetail('<fg=red>Changed</>', $path);
        }

        if ($conflicts !== []) {
            $this->components->error(count($conflicts).' '.Str::plural('migration file', count($conflicts)).' differ from the generated content and were left unchanged. Unless the edit is intentional, delete the file and run chatom:schema:sync again.');
        }

        if ($missing !== []) {
            $this->components->warn(count($missing).' '.Str::plural('migration file', count($missing))." missing, {$present} up to date. Run chatom:schema:sync to write them.");

            return;
        }

        if ($check) {
            $this->components->info("{$present} migration ".Str::plural('file', $present).' up to date.');

            return;
        }

        $this->components->info('Wrote '.count($written).' migration '.Str::plural('file', count($written)).", {$present} already up to date.");
    }
}
