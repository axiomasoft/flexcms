<?php

declare(strict_types=1);

namespace Chatom\Schema\Testing;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Data\SchemaFinding;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaComparator;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Filesystem\Filesystem;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Retains the schema compiler, runner and doctor used by package fixtures. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SchemaTesting
{
    /**
     * @param  array<string, mixed>  $configuration
     * @param  list<string>  $excluded
     */
    public static function migrate(SchemaSpace $target, array $configuration, array $excluded): void
    {
        $compiled = self::compile($target, $configuration, $excluded);
        $runner = new SchemaStepRunner($compiled, resolve('db'));
        $connection = resolve('db')->connection($target->connection);

        if ($connection->getSchemaBuilder()->hasTable($target->table('space_state'))) {
            $runner->assertNoDrift($target, $connection);
        }
        $journal = self::journal($target);
        $ran = array_flip($journal->getRan());
        $batch = $journal->getNextBatchNumber();
        foreach ($compiled->plan($target->id) as $step) {
            if (isset($ran[$step->migration])) {
                continue;
            }
            $tables = $runner->createdBy($target, $step, $connection);

            if ($tables !== [] && $connection->getSchemaBuilder()->hasTable(substr($tables[0], strlen($connection->getTablePrefix())))) {
                $journal->log($step->migration, $batch);

                continue;
            }
            $runner->up($step->space, $step->component, $step->step);
            $journal->log($step->migration, $batch);
        }
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @param  list<string>  $excluded
     */
    public static function table(SchemaSpace $target, array $configuration, array $excluded, string $entity): void
    {
        $compiled = self::compile($target, $configuration, $excluded);
        $runner = new SchemaStepRunner($compiled, resolve('db'));
        $connection = resolve('db')->connection($target->connection);

        if ($entity !== 'space_state' && ! $connection->getSchemaBuilder()->hasTable($target->table('space_state'))) {
            $first = $compiled->plan($target->id)[0];
            $runner->up($first->space, $first->component, $first->step);
        }
        foreach ($compiled->plan($target->id) as $step) {
            if (in_array($target->databaseTable($entity), $runner->createdBy($target, $step, $connection), true)) {
                $runner->up($step->space, $step->component, $step->step);

                return;
            }
        }

        throw new LogicException("No baseline step owns [{$entity}].");
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @param  list<string>  $excluded
     */
    public static function rollback(SchemaSpace $target, array $configuration, array $excluded): void
    {
        $compiled = self::compile($target, $configuration, $excluded);
        $runner = new SchemaStepRunner($compiled, resolve('db'));
        $journal = self::journal($target);
        foreach (array_reverse($compiled->plan($target->id)) as $step) {
            $runner->down($step->space, $step->component, $step->step);
            $journal->delete((object) ['migration' => $step->migration]);
        }
    }

    /** Fixture migrations use Laravel's journal on their own isolated connection, including ALTER steps. */
    private static function journal(SchemaSpace $target): DatabaseMigrationRepository
    {
        $journal = new DatabaseMigrationRepository(resolve('db'), 'migrations');
        $journal->setSource($target->connection);

        if (! $journal->repositoryExists()) {
            $journal->createRepository();
        }

        return $journal;
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @param  list<string>  $excluded
     */
    private static function compile(SchemaSpace $target, array $configuration, array $excluded): CompiledSchema
    {
        $baseline = resolve(CompiledSchema::class);
        $ids = $baseline->applicable[$target->id] ?? array_values(array_diff(array_keys($baseline->components), $excluded));
        $components = [];
        foreach ($ids as $id) {
            $components[] = new class($id, $baseline->components[$id]) implements SchemaComponent
            {
                /** @param array{tables: list<string>, depends_on: list<string>, steps: array<string, class-string<SchemaStep>>, retired?: array<string, string>} $definition */
                public function __construct(private readonly string $name, private array $definition) {}

                public function id(): string
                {
                    return $this->name;
                }

                public function tables(): array
                {
                    return $this->definition['tables'];
                }

                public function steps(): array
                {
                    return $this->definition['steps'];
                }

                public function dependsOn(): array
                {
                    return $this->definition['depends_on'];
                }

                public function appliesTo(SchemaSpace $space): bool
                {
                    return true;
                }
            };
        }
        $compiled = (new SchemaCompiler)->compile($components, [$target], [$target->connection => ConnectionIdentity::of($target->connection, $configuration)]);

        app()->instance(CompiledSchema::class, new CompiledSchema(
            $baseline->components,
            [...$baseline->spaces, $target->id => $target],
            [...$baseline->applicable, $target->id => $compiled->applicable[$target->id]],
        ));

        return $compiled;
    }

    public static function syncMigrationFiles(string $directory): void
    {
        $compiled = resolve(CompiledSchema::class);
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        app()->instance(SchemaPaths::class, new SchemaPaths($directory));
        new SchemaMigrationFiles($files)->sync(
            $compiled, $directory, resolve(MigrationJournal::class)->files(), dryRun: false,
        );
    }

    /**
     * @param  callable(SchemaSpace): void  $assertMigrated
     * @param  callable(list<object>, SchemaSpace): void  $assertFindings
     * @param  callable(bool, string): void  $assertRollback
     */
    public static function exercise(string $sourceId, callable $assertMigrated, callable $assertFindings, callable $assertRollback): void
    {
        $baseline = resolve(CompiledSchema::class);
        $source = $baseline->spaces[$sourceId];
        $components = $baseline->applicable[$source->id];
        $spaces = [];

        foreach ([IdStrategy::Bigint, IdStrategy::Uuid7] as $strategy) {
            $id = 'contract_'.$strategy->value;
            $spaces[$id] = new SchemaSpace($id, false, $source->connection, $source->connectionPrefix, $strategy, 'ct_'.bin2hex(random_bytes(5)));
        }
        $compiled = new CompiledSchema($baseline->components, $spaces, array_fill_keys(array_keys($spaces), $components));
        $runner = new SchemaStepRunner($compiled, resolve(DatabaseManager::class));
        $doctor = new SchemaDoctor($compiled, $runner, new SchemaInspector, new SchemaComparator);
        $applied = [];

        try {
            foreach ($spaces as $space) {
                foreach ($compiled->plan($space->id) as $step) {
                    $runner->up($step->space, $step->component, $step->step);
                    $applied[] = $step;
                }
                $journal = array_map(static fn (PlannedStep $step): string => $step->migration, $compiled->plan($space->id));
                $assertMigrated($space);
                $findings = $doctor->inspect($space->id, $journal);

                // SQLite cannot prove full definitions or distinguish an INTEGER PRIMARY KEY
                // from an explicit identity. PostgreSQL/MySQL must pass the full doctor.
                // SQLite still checks columns, keys, indexes, foreign keys and rollback.
                if ($runner->connection($space)->getDriverName() === 'sqlite') {
                    $findings = array_values(array_filter($findings, static fn (SchemaFinding $finding): bool => ! in_array($finding->kind, ['column-definition-unverified', 'index-definition-unverified', 'foreign-key-definition-unverified', 'object-definition-unverified', 'column-auto-increment'], true)));
                }
                $assertFindings($findings, $space);
            }
        } finally {
            foreach (array_reverse($applied) as $step) {
                $runner->down($step->space, $step->component, $step->step);
            }
        }
        foreach ($spaces as $space) {
            foreach ($components as $component) {
                foreach ($compiled->components[$component]['tables'] as $table) {
                    $assertRollback($runner->connection($space)->getSchemaBuilder()->hasTable($space->table($table)), $table);
                }
            }
        }
    }
}
