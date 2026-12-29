<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Packman\Attributes\Internal;

/**
 * Journal/file state of every expected migration plus the registered-but-gone and the orphans. Pure: the caller passes
 * the journal (migrations table), the migration files the migrator sees and the schema registry rows. Table presence
 * (missing-object/unexpected-object) is added by the command from hasTable() on the space connection.
 *
 * States: applied · pending (file, no journal) · missing-file (neither; run chatom:schema:sync) ·
 * applied-without-file (journal, file deleted) · unregistered (a registry row whose component is not in the compiled
 * graph: the package is not registered, its tables and rows stay) · orphaned (a chatom migration file or journal row
 * that is neither expected nor in the registry). A step a compiled component retired stays in old journals without a
 * step to run: it is neither orphaned nor listed.
 *
 * @phpstan-import-type RegistryRow from SchemaStepRunner
 */
#[Internal]
final class SchemaStatus
{
    public const string CHATOM_MIGRATION = '/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_/';

    /**
     * @param  list<string>  $journal  migration names in the migrations table
     * @param  array<string, string>  $files  migration name => path
     * @param  list<RegistryRow>  $registry  rows of the schema registry
     * @return list<array{space: string, component: string, step: string, migration: string, state: string, connection?: string, tables?: list<string>}>
     */
    public function rows(CompiledSchema $schema, array $journal, array $files, ?string $space = null, array $registry = []): array
    {
        $ran = array_flip($journal);
        $rows = [];
        $expected = [];

        foreach ($schema->plan($space) as $step) {
            $expected[$step->migration] = true;
            $state = match (true) {
                isset($ran[$step->migration]) && isset($files[$step->migration]) => 'applied',
                isset($ran[$step->migration]) => 'applied-without-file',
                isset($files[$step->migration]) => 'pending',
                default => 'missing-file',
            };
            $rows[] = ['space' => $step->space, 'component' => $step->component, 'step' => $step->step, 'migration' => $step->migration, 'state' => $state];
        }

        foreach (self::unregistered($schema, $registry) as $entry) {
            if ($space !== null && $entry['space'] !== $space) {
                continue;
            }

            $expected[$entry['migration']] = true;
            $rows[] = [
                'space' => $entry['space'], 'component' => $entry['component'], 'step' => $entry['step'], 'migration' => $entry['migration'],
                'state' => 'unregistered', 'connection' => $entry['connection'], 'tables' => $entry['tables'],
            ];
        }

        if ($space === null) {
            $retired = $this->retired($schema);
            $names = array_unique([...$journal, ...array_keys($files)]);
            sort($names);

            foreach ($names as $name) {
                if (preg_match(self::CHATOM_MIGRATION, $name) === 1 && ! isset($expected[$name]) && ! isset($retired[$name])) {
                    $rows[] = ['space' => '?', 'component' => '?', 'step' => '?', 'migration' => $name, 'state' => 'orphaned'];
                }
            }
        }

        return $rows;
    }

    /**
     * Registry rows whose (space, component) is not in the compiled graph: the package is not registered any more.
     *
     * @param  list<RegistryRow>  $rows
     * @return list<RegistryRow>
     */
    public static function unregistered(CompiledSchema $schema, array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => ! $schema->applies($row['space'], $row['component'])));
    }

    /** @return array<string, true> migration names of the retired steps of the components that apply to each space */
    private function retired(CompiledSchema $schema): array
    {
        $retired = [];

        foreach ($schema->applicable as $spaceId => $componentIds) {
            foreach ($componentIds as $componentId) {
                foreach (array_keys($schema->components[$componentId]['retired'] ?? []) as $stepId) {
                    $retired[SchemaNames::migration(SchemaNames::spaceSlug($spaceId), $componentId, $stepId)] = true;
                }
            }
        }

        return $retired;
    }
}
