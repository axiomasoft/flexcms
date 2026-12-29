<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\SpaceSchema;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;

/**
 * Runs one planned step for StepMigration and replays steps for doctor/repair/status. The migrator has already
 * opened the transaction on the space connection when the grammar supports DDL transactions (PostgreSQL).
 *
 * It also keeps the schema registry: one row per applied step in the table of the registry component (default space),
 * holding what a migration name cannot give back — the original space id, its connection, the component and its
 * dependencies and tables — so a component whose package is gone is still known. Every registry method is a no-op
 * until the registry component is compiled and its table exists.
 *
 * @phpstan-type RegistryRow array{migration: string, space: string, connection: string, component: string, step: string, depends_on: list<string>, tables: list<string>}
 */
#[Internal]
final readonly class SchemaStepRunner
{
    /** The step that creates space_state; every later step checks the space against it. */
    public const string STATE_STEP = '2026_10_01_000001_create_space_state';

    /** The component whose table is the schema registry. */
    public const string REGISTRY_COMPONENT = 'registry';

    private const string REGISTRY_TABLE = 'schema_registry';

    private const array REGISTRY_COLUMNS = ['space', 'connection', 'component', 'step', 'depends_on', 'tables', 'applied_at'];

    public function __construct(
        private CompiledSchema $schema,
        private ConnectionResolverInterface $connections,
    ) {}

    /** Connection name for the migrator, or null for an unknown space (up() then reports it). */
    public function connectionFor(string $space): ?string
    {
        return $this->schema->space($space)?->connection;
    }

    public function up(string $space, string $component, string $step): void
    {
        [$target, $planned] = $this->resolve($space, $component, $step);
        $connection = $this->connection($target);

        if ($planned->step !== self::STATE_STEP) {
            $this->assertNoDrift($target, $connection);
        }

        $created = $this->createdBy($target, $planned, $connection);
        $present = array_values(array_filter($created, fn (string $table): bool => $connection->getSchemaBuilder()->hasTable(substr($table, strlen($connection->getTablePrefix())))));

        if ($present !== []) {
            throw SchemaStateException::objectsExist($space, $component, $step, implode(', ', $present));
        }

        $this->step($planned)->up($this->spaceSchema($target, $planned, new LiveSchemaWriter($connection)));
    }

    /** The `down()` of one step, in a transaction where the grammar supports transactional DDL (PostgreSQL). */
    public function downAtomically(string $space, string $component, string $step): void
    {
        [$target] = $this->resolve($space, $component, $step);
        $connection = $this->connection($target);
        $work = fn () => $this->down($space, $component, $step);

        $connection->getSchemaBuilder();
        $connection->getSchemaGrammar()->supportsSchemaTransactions() ? $connection->transaction($work) : $work();
    }

    public function down(string $space, string $component, string $step): void
    {
        [$target, $planned] = $this->resolve($space, $component, $step);
        $connection = $this->connection($target);
        $recorded = $this->recordedFingerprint($target, $connection);

        // A populated physical space with another stored ID is not an uninstalled baseline.
        // Refuse rollback as well as upgrade; a config rename grants no authority to drop its tables.
        if ($recorded === null) {
            $this->assertStoredIdentity($target, $connection);
        }

        // Verify a recorded definition; a space whose state was never recorded has nothing to drift from.
        if ($recorded !== null && $recorded !== $target->fingerprint()) {
            throw SchemaStateException::drift($target->id, $recorded, $target->fingerprint());
        }
        $this->step($planned)->down($this->spaceSchema($target, $planned, new LiveSchemaWriter($connection)));
    }

    /**
     * Expected schema after the given steps (in migration order), recorded without touching the database.
     *
     * @param  list<PlannedStep>  $steps
     */
    public function record(SchemaSpace $space, array $steps, Connection $connection): ExpectedSchema
    {
        $writer = new RecordingSchemaWriter($connection);

        foreach ($steps as $planned) {
            $this->step($planned)->up($this->spaceSchema($space, $planned, $writer));
        }

        return $writer->schema;
    }

    /** @return list<string> database tables the step creates (tables after it minus tables before it) */
    public function createdBy(SchemaSpace $space, PlannedStep $planned, Connection $connection): array
    {
        $before = [];

        foreach ($this->schema->plan($space->id) as $candidate) {
            if ($candidate->migration === $planned->migration) {
                break;
            }

            $before[] = $candidate;
        }

        $old = $this->record($space, $before, $connection)->tableNames();
        $new = $this->record($space, [...$before, $planned], $connection)->tableNames();

        return array_values(array_diff($new, $old));
    }

    public function connection(SchemaSpace $space): Connection
    {
        /** @var Connection */
        return $this->connections->connection($space->connection);
    }

    public function assertNoDrift(SchemaSpace $space, Connection $connection): void
    {
        $recorded = $this->recordedFingerprint($space, $connection);

        if ($recorded === null) {
            $this->assertStoredIdentity($space, $connection);

            throw SchemaStateException::coreMissing($space->id);
        }

        if ($recorded !== $space->fingerprint()) {
            throw SchemaStateException::drift($space->id, $recorded, $space->fingerprint());
        }
    }

    public function recordedFingerprint(SchemaSpace $space, Connection $connection): ?string
    {
        $table = $space->table('space_state');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return null;
        }

        $fingerprint = $connection->table($table)->where('space', $space->id)->value('fingerprint');

        return is_string($fingerprint) ? $fingerprint : null;
    }

    private function assertStoredIdentity(SchemaSpace $space, Connection $connection): void
    {
        $table = $space->table('space_state');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return;
        }
        $stored = $connection->table($table)->where('space', '!=', $space->id)->value('space');

        if (is_string($stored)) {
            throw new SchemaStateException(
                ErrorCode::SchemaConflict->value,
                ErrorCode::SchemaConflict->category(),
                "Configured space [{$space->id}] uses storage owned by stored space [{$stored}]. ".
                "Restore the original space id [{$stored}] in configuration before migrating or rolling back; ".
                'keep the existing tables, space_state and migration journal.',
                ['space' => $space->id, 'stored_space' => $stored],
            );
        }
    }

    /** Upserts the registry row of a step that has just been applied. */
    public function recordInRegistry(string $space, string $component, string $step): void
    {
        $planned = $this->schema->find($space, $component, $step);
        $target = $this->registry();

        if ($planned instanceof PlannedStep && $target !== null) {
            [$connection, $table] = $target;
            $connection->table($table)->upsert([$this->registryRow($planned->space, $planned->component, $planned->step, $planned->migration)], ['migration'], self::REGISTRY_COLUMNS);
        }
    }

    /** Deletes the registry row of a step that has just been rolled back. */
    public function forgetInRegistry(string $migration): void
    {
        $target = $this->registry();

        if ($target !== null) {
            [$connection, $table] = $target;
            $connection->table($table)->where('migration', $migration)->delete();
        }
    }

    /**
     * Inserts the rows of steps that are in the journal but not in the registry (installations that applied them
     * before the registry existed). That includes the steps a component retired: they stay in old journals, and the
     * component they belong to is still known once its package is gone. Existing rows are left as they are. Returns
     * the number of rows added.
     *
     * @param  list<string>  $journal  migration names in the migrations table
     */
    public function reconcileRegistry(array $journal, ?string $space = null): int
    {
        $target = $this->registry();

        if ($target === null) {
            return 0;
        }

        [$connection, $table] = $target;
        $ran = array_flip($journal);
        $known = array_flip(array_column($this->registryRows($space), 'migration'));
        $missing = [];

        foreach ($this->schema->plan($space) as $planned) {
            if (isset($ran[$planned->migration]) && ! isset($known[$planned->migration])) {
                $missing[] = $this->registryRow($planned->space, $planned->component, $planned->step, $planned->migration);
            }
        }

        foreach ($this->schema->applicable as $spaceId => $componentIds) {
            if ($space !== null && $spaceId !== $space) {
                continue;
            }

            foreach ($componentIds as $componentId) {
                foreach (array_keys($this->schema->components[$componentId]['retired'] ?? []) as $stepId) {
                    $migration = SchemaNames::migration(SchemaNames::spaceSlug($spaceId), $componentId, $stepId);

                    if (isset($ran[$migration]) && ! isset($known[$migration])) {
                        $missing[] = $this->registryRow($spaceId, $componentId, $stepId, $migration);
                    }
                }
            }
        }

        foreach (array_chunk($missing, 100) as $chunk) {
            $connection->table($table)->insertOrIgnore($chunk);
        }

        return count($missing);
    }

    /** Deletes the rows of the steps a component retired in one space (its tables are gone with the uninstall). */
    public function forgetRetiredInRegistry(string $space, string $component): void
    {
        foreach (array_keys($this->schema->components[$component]['retired'] ?? []) as $stepId) {
            $this->forgetInRegistry(SchemaNames::migration(SchemaNames::spaceSlug($space), $component, $stepId));
        }
    }

    /** @return list<RegistryRow> ordered by migration name; empty while there is no registry table */
    public function registryRows(?string $space = null): array
    {
        $target = $this->registry();

        if ($target === null) {
            return [];
        }

        [$connection, $table] = $target;
        $query = $connection->table($table)->orderBy('migration');

        if ($space !== null) {
            $query->where('space', $space);
        }

        $rows = [];

        foreach ($query->get() as $row) {
            $rows[] = [
                'migration' => Values::string($row->migration),
                'space' => Values::string($row->space),
                'connection' => Values::string($row->connection),
                'component' => Values::string($row->component),
                'step' => Values::string($row->step),
                'depends_on' => $this->list($row->depends_on),
                'tables' => $this->list($row->tables),
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function registryRow(string $spaceId, string $componentId, string $step, string $migration): array
    {
        /** @var SchemaSpace $space */
        $space = $this->schema->space($spaceId);
        $component = $this->schema->components[$componentId];

        return [
            'migration' => $migration,
            'space' => $spaceId,
            'connection' => $space->connection,
            'component' => $componentId,
            'step' => $step,
            'depends_on' => json_encode($component['depends_on'], JSON_THROW_ON_ERROR),
            'tables' => json_encode(array_map($space->databaseTable(...), $component['tables']), JSON_THROW_ON_ERROR),
            'applied_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /** @return array{0: Connection, 1: string}|null the default-space connection and the table, or null without a registry */
    private function registry(): ?array
    {
        $default = $this->schema->space('default');

        if (! $default instanceof SchemaSpace || ! $this->schema->applies('default', self::REGISTRY_COMPONENT)) {
            return null;
        }

        $connection = $this->connection($default);
        $table = $default->table(self::REGISTRY_TABLE);

        return $connection->getSchemaBuilder()->hasTable($table) ? [$connection, $table] : null;
    }

    /** @return list<string> */
    private function list(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : $json;

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }

    private function spaceSchema(SchemaSpace $space, PlannedStep $planned, SchemaWriter $writer): SpaceSchema
    {
        return SpaceSchemaFactory::make(
            $space,
            $planned->component,
            $this->schema->components[$planned->component]['tables'],
            $this->schema->referenceable($planned->component),
            $writer,
            $this->schema->tableOwners(),
            $planned->step,
        );
    }

    /** @return array{0: SchemaSpace, 1: PlannedStep} */
    private function resolve(string $space, string $component, string $step): array
    {
        $target = $this->schema->space($space);

        if (! $target instanceof SchemaSpace) {
            throw SchemaStateException::unknownSpace($space, "{$component}/{$step}");
        }

        if (! isset($this->schema->components[$component])) {
            throw SchemaStateException::componentUnavailable($space, $component, $step);
        }

        if (! isset($this->schema->components[$component]['steps'][$step])) {
            $replacement = $this->schema->components[$component]['retired'][$step] ?? null;

            throw $replacement === null
                ? SchemaStateException::unknownStep($component, $step)
                : SchemaStateException::retiredStep($component, $step, $replacement);
        }

        $planned = $this->schema->find($space, $component, $step);

        if (! $planned instanceof PlannedStep) {
            throw SchemaStateException::notApplicable($space, $component);
        }

        return [$target, $planned];
    }

    private function step(PlannedStep $planned): SchemaStep
    {
        return new ($planned->class);
    }
}
