<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Data\SchemaFinding;
use Packman\Attributes\Internal;

/**
 * doctor (inspect), repair (record one step / accept a changed definition) and uninstall (plan the downs of one
 * component). Read-only except the journal row / space_state row the commands write after a successful check;
 * nothing here drops, alters or renames a database object on its own.
 */
#[Internal]
final readonly class SchemaDoctor
{
    /** A registry row whose component is not in the compiled graph (warning). */
    public const string COMPONENT_UNREGISTERED = 'SCHEMA_COMPONENT_UNREGISTERED';

    /** Uninstall refused: another component of the space requires this one. */
    public const string UNINSTALL_DEPENDENT = 'SCHEMA_UNINSTALL_DEPENDENT';

    /** A table override of a space names no table of a compiled component (warning). */
    public const string TABLE_OVERRIDE_UNKNOWN = 'SPACE_TABLE_OVERRIDE_UNKNOWN';

    public function __construct(
        private CompiledSchema $schema,
        private SchemaStepRunner $runner,
        private SchemaInspector $inspector,
        private SchemaComparator $comparator,
    ) {}

    /**
     * @param  list<string>  $journal
     * @return list<SchemaFinding>
     */
    public function inspect(string $spaceId, array $journal, bool $withDrift = true): array
    {
        $space = $this->space($spaceId);
        $connection = $this->runner->connection($space);
        $findings = [];

        if ($withDrift) {
            $recorded = $this->runner->recordedFingerprint($space, $connection);

            if ($recorded !== null && $recorded !== $space->fingerprint()) {
                $findings[] = new SchemaFinding($space->databaseTable('space_state'), 'space-drift', $space->id, substr($space->fingerprint(), 0, 12), substr($recorded, 0, 12));
            }
        }

        $expected = $this->runner->record($space, $this->applied($space->id, $journal), $connection);
        $all = $this->inspector->tables($connection);
        $actual = $this->inspector->actual($connection, array_values(array_intersect($expected->tableNames(), $all)), $expected);

        $compared = $this->comparator->compare($expected, $actual, $connection->getDriverName(), $this->candidates($space, $all));

        // An unregistered component keeps its tables: a table the registry lists for it is not a finding (the doctor
        // warns about the component instead).
        $kept = array_flip($this->keptTables());
        $compared = array_values(array_filter($compared, static fn (SchemaFinding $finding): bool => $finding->kind !== 'unexpected-table' || ! isset($kept[$finding->table])));

        return [...$findings, ...$compared];
    }

    /**
     * Lifecycle notes that do not make the schema wrong: components whose package is not registered any more and
     * table overrides that name no table of a compiled component.
     *
     * @return list<array{code: string, space: string, line: string}>
     */
    public function warnings(?string $spaceId = null): array
    {
        $warnings = [];
        $components = [];

        foreach (SchemaStatus::unregistered($this->schema, $this->runner->registryRows()) as $row) {
            $components[$row['space']][$row['component']] = array_values(array_unique([...$components[$row['space']][$row['component']] ?? [], ...$row['tables']]));
        }

        foreach ($components as $space => $byComponent) {
            foreach ($byComponent as $component => $tables) {
                if ($spaceId === null || $spaceId === $space) {
                    $warnings[] = ['code' => self::COMPONENT_UNREGISTERED, 'space' => $space, 'line' => sprintf(
                        '%s [%s] %s: package not registered; %d tables kept (%s). Reinstall the package, or run chatom:schema:uninstall --space=%s --component=%s --force while it is installed.',
                        self::COMPONENT_UNREGISTERED, $space, $component, count($tables), implode(', ', $tables), $space, $component,
                    )];
                }
            }
        }

        $known = array_merge(...array_map(static fn (array $component): array => $component['tables'], array_values($this->schema->components)));

        foreach ($this->schema->spaces as $space) {
            if ($spaceId !== null && $spaceId !== $space->id) {
                continue;
            }

            foreach (array_diff(array_keys($space->tables), $known) as $logical) {
                $warnings[] = ['code' => self::TABLE_OVERRIDE_UNKNOWN, 'space' => $space->id, 'line' => sprintf('%s [%s] %s', self::TABLE_OVERRIDE_UNKNOWN, $space->id, $logical)];
            }
        }

        return $warnings;
    }

    /**
     * Migration name to write into the journal when every object the step creates exists exactly as recorded.
     *
     * @param  list<string>  $journal
     */
    public function repairStep(string $spaceId, string $component, string $step, array $journal): string
    {
        $space = $this->space($spaceId);
        $planned = $this->schema->find($spaceId, $component, $step)
            ?? throw SchemaStateException::repairRefused("Space [{$spaceId}] has no step [{$component}/{$step}].");

        if (in_array($planned->migration, $journal, true)) {
            throw SchemaStateException::repairRefused("Step [{$component}/{$step}] of space [{$spaceId}] is already in the migrations journal.");
        }

        $connection = $this->runner->connection($space);
        $created = $this->runner->createdBy($space, $planned, $connection);

        if ($created === []) {
            throw SchemaStateException::repairRefused("Step [{$component}/{$step}] creates no table; repair records only steps whose objects can be verified.");
        }

        $expected = $this->runner->record($space, $this->upTo($spaceId, $planned), $connection);
        $scope = new ExpectedSchema;
        $scope->tables = array_intersect_key($expected->tables, array_flip($created));
        $actual = $this->inspector->actual($connection, array_values(array_intersect($created, $this->inspector->tables($connection))), $scope);
        $findings = $this->comparator->compare($scope, $actual, $connection->getDriverName());

        if ($findings !== []) {
            throw SchemaStateException::repairRefused(
                "Step [{$component}/{$step}] of space [{$spaceId}] does not match the database; fix or drop the objects by hand (they may hold data):\n - ".
                implode("\n - ", array_map(static fn (SchemaFinding $finding): string => $finding->line(), $findings)),
            );
        }

        return $planned->migration;
    }

    /**
     * Rewrites space_state after the operator changed the definition and renamed the objects: allowed only when the
     * database matches the new definition exactly.
     *
     * @param  list<string>  $journal
     */
    public function acceptDefinition(string $spaceId, array $journal): void
    {
        $space = $this->space($spaceId);
        $findings = $this->inspect($spaceId, $journal, withDrift: false);

        if ($findings !== []) {
            throw SchemaStateException::repairRefused(
                "Space [{$spaceId}] does not match its current definition:\n - ".implode("\n - ", array_map(static fn (SchemaFinding $finding): string => $finding->line(), $findings)),
            );
        }

        $connection = $this->runner->connection($space);
        $row = $space->stateRow();
        $updated = $connection->table($space->table('space_state'))->where('space', $space->id)->update([
            ...$row,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        if ($updated === 0) {
            throw SchemaStateException::repairRefused("Space [{$spaceId}] has no space_state row to accept.");
        }
    }

    /**
     * Applied steps of one component in reverse order, refusing while another component of the space depends on it —
     * one the registry lists (registered or not) or an applied compiled one.
     *
     * @param  list<string>  $journal
     * @return list<PlannedStep>
     */
    public function uninstallPlan(string $spaceId, string $component, array $journal): array
    {
        $space = $this->space($spaceId);
        $dependents = [];

        foreach ($this->runner->registryRows($spaceId) as $row) {
            if ($row['component'] !== $component && in_array($component, $row['depends_on'], true)) {
                $dependents[$row['component']] = true;
            }
        }

        foreach ($this->schema->components as $id => $definition) {
            if (in_array($component, $definition['depends_on'], true) && array_any($this->applied($spaceId, $journal), static fn (PlannedStep $step): bool => $step->component === $id)) {
                $dependents[$id] = true;
            }
        }

        if ($dependents !== []) {
            $names = array_keys($dependents);
            sort($names);

            throw SchemaStateException::repairRefused(sprintf('%s [%s] %s is required by %s', self::UNINSTALL_DEPENDENT, $spaceId, $component, implode(', ', $names)));
        }

        $steps = array_values(array_filter($this->applied($spaceId, $journal), static fn (PlannedStep $step): bool => $step->component === $component));

        if ($steps !== []) {
            $this->runner->assertNoDrift($space, $this->runner->connection($space));
        }

        return array_reverse($steps);
    }

    /**
     * @param  list<string>  $journal
     * @return list<PlannedStep>
     */
    public function applied(string $spaceId, array $journal): array
    {
        $ran = array_flip($journal);

        return array_values(array_filter($this->schema->plan($spaceId), static fn (PlannedStep $step): bool => isset($ran[$step->migration])));
    }

    /** @return list<PlannedStep> */
    private function upTo(string $spaceId, PlannedStep $planned): array
    {
        $steps = [];

        foreach ($this->schema->plan($spaceId) as $step) {
            $steps[] = $step;

            if ($step->migration === $planned->migration) {
                break;
            }
        }

        return $steps;
    }

    /** @return list<string> database tables of every unregistered component, in any space */
    private function keptTables(): array
    {
        return array_values(array_unique(array_merge([], ...array_map(
            static fn (array $row): array => $row['tables'],
            SchemaStatus::unregistered($this->schema, $this->runner->registryRows()),
        ))));
    }

    /**
     * Existing tables named like this space's tables that no step expects: same connection prefix + table prefix,
     * excluding tables of other schema spaces whose longer prefix starts with ours (e.g. `chatom_forum_*` vs `chatom_*`).
     *
     * @param  list<string>  $all
     * @return list<string>
     */
    private function candidates(SchemaSpace $space, array $all): array
    {
        $mine = $space->connectionPrefix.$space->tablePrefix.'_';
        $others = [];

        foreach ($this->schema->spaces as $other) {
            if ($other->id === $space->id || $other->connection !== $space->connection) {
                continue;
            }

            $others[] = $other->connectionPrefix.$other->tablePrefix.'_';

            foreach (array_keys($other->tables) as $logical) {
                $others[] = $other->databaseTable($logical);
            }
        }

        return array_values(array_filter($all, static function (string $table) use ($mine, $others): bool {
            if (! str_starts_with($table, $mine)) {
                return false;
            }

            return array_all($others, fn (string $other): bool => strlen($other) <= strlen($mine) || ! str_starts_with($table, $other));
        }));
    }

    private function space(string $spaceId): SchemaSpace
    {
        return $this->schema->space($spaceId) ?? throw SchemaStateException::unknownSpace($spaceId, 'doctor');
    }
}
