<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Compares each space's actual schema with the schema its applied steps produce. Read-only.
 * Exit 1 on any finding, including definitions the database cannot report (SQLite); the summary separates the two.
 * Warnings (a component whose package is not registered, a table override nobody uses) are listed but never fail it.
 */
#[Internal]
final class SchemaDoctorCommand extends Command
{
    protected $signature = 'chatom:schema:doctor {--space= : Only this space} {--json : Machine-readable output}';

    protected $description = 'Check the chatom tables, columns, indexes and constraints of every space';

    public function handle(CompiledSchema $schema, SchemaDoctor $doctor, MigrationJournal $journal): int
    {
        $only = $this->option('space');
        $ran = $journal->ran();
        $all = [];
        $unverified = 0;

        foreach (array_keys($schema->spaces) as $space) {
            if (is_string($only) && $only !== $space) {
                continue;
            }

            foreach ($doctor->inspect($space, $ran) as $finding) {
                $all[] = ['space' => $space, 'finding' => $finding->line(), 'kind' => $finding->kind, 'severity' => 'error'];
                $unverified += $finding->unverified() ? 1 : 0;
            }
        }

        $warnings = $doctor->warnings(is_string($only) ? $only : null);

        if ($this->option('json')) {
            $rows = [...$all, ...array_map(static fn (array $warning): array => [
                'space' => $warning['space'], 'finding' => $warning['line'], 'kind' => $warning['code'], 'severity' => 'warning',
            ], $warnings)];
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            foreach ($all as $row) {
                $this->line("[{$row['space']}] {$row['finding']}");
            }

            foreach ($warnings as $warning) {
                $this->components->warn($warning['line']);
            }

            $this->printSummary(total: count($all), unverified: $unverified);
        }

        return $all === [] ? self::SUCCESS : self::FAILURE;
    }

    private function printSummary(int $total, int $unverified): void
    {
        $structural = $total - $unverified;

        if ($total === 0) {
            $this->components->info('The schema matches the applied migrations.');

            return;
        }

        if ($structural > 0) {
            $this->components->error("{$structural} schema ".Str::plural('difference', $structural).'. Run chatom:schema:status, then chatom:schema:repair after fixing the objects by hand.');
        }

        if ($unverified > 0) {
            $this->components->info("{$unverified} ".Str::plural('definition', $unverified).' the database cannot report (expected on SQLite); their presence was checked.');
        }
    }
}
