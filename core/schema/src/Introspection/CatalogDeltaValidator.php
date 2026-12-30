<?php

declare(strict_types=1);

namespace FlexCMS\Schema\Introspection;

use FlexCMS\Schema\Data\SchemaCatalogSnapshot;
use FlexCMS\Schema\Exceptions\SchemaPlanException;

/**
 * Validates upgrade immutability, table/index map completeness, and expansion-phase
 * compatibility between previous and expected PostgreSQL catalog snapshots.
 */
final readonly class CatalogDeltaValidator
{
    /**
     * @param  array<string, string>  $seenMigrationNames
     */
    public function assertPreviousMigrationsExist(SchemaCatalogSnapshot $previousCatalog, array $seenMigrationNames): void
    {
        foreach ($previousCatalog->appliedMigrationNames() as $prevMig) {
            if (! isset($seenMigrationNames[$prevMig])) {
                throw new SchemaPlanException(
                    'missing_migration_file',
                    "Previously applied migration '{$prevMig}' from prior release is missing from planned sets.",
                    ['migration' => $prevMig],
                );
            }
        }
    }

    /**
     * @param  array<string, string>  $tableOwners
     * @param  list<array<string, mixed>>  $migrations
     */
    public function assertMapCompleteness(
        SchemaCatalogSnapshot $expectedCatalog,
        array $tableOwners,
        array $migrations,
    ): void {
        $expectedTables = $expectedCatalog->schemaTables();
        $expectedTableLookup = array_fill_keys($expectedTables, true);
        foreach ($expectedTables as $tbl) {
            if (! isset($tableOwners[$tbl])) {
                throw new SchemaPlanException(
                    'incomplete_table_map',
                    "Expected catalog table '{$tbl}' has no owning migration in schema plan/map.",
                    ['table' => $tbl],
                );
            }
        }
        foreach ($tableOwners as $tbl => $ownerSet) {
            if (! isset($expectedTableLookup[$tbl])) {
                throw new SchemaPlanException(
                    'incomplete_table_map',
                    "Planned table '{$tbl}' owned by '{$ownerSet}' is missing from expectedCatalog.",
                    ['table' => $tbl, 'setId' => $ownerSet],
                );
            }
        }
        foreach ($migrations as $mig) {
            foreach ($mig['indexes'] as $idxSpec) {
                $tbl = $idxSpec['table'];
                $idxName = $idxSpec['name'];
                if (! isset($expectedCatalog->indexes[$tbl][$idxName])) {
                    throw new SchemaPlanException(
                        'incomplete_index_map',
                        "Planned index '{$idxName}' on '{$tbl}' owned by '{$mig['setId']}' is missing from expectedCatalog.",
                        ['index' => $idxName, 'table' => $tbl, 'setId' => $mig['setId'], 'migration' => $mig['migration']],
                    );
                }
            }
        }
    }

    /**
     * Verifies clean catalog delta (previousCatalog -> expectedCatalog) satisfies expansion-phase compatibility.
     *
     * @param  array<string, string>  $tableOwners
     * @param  list<array{migration: string, setId: string, code: string, message: string, detail?: string}>  $compatibilityIssues
     */
    public function validateCompatibility(
        SchemaCatalogSnapshot $previous,
        SchemaCatalogSnapshot $expected,
        array $tableOwners,
        array &$compatibilityIssues,
    ): void {
        foreach ($previous->relations as $rel => $prevMeta) {
            if ($rel === 'migrations') {
                continue;
            }
            if (! isset($expected->relations[$rel])) {
                $compatibilityIssues[] = [
                    'migration' => 'catalog_delta',
                    'setId' => $tableOwners[$rel] ?? 'unknown',
                    'code' => 'incompatible_drop',
                    'message' => "Relation '{$rel}' from previous release is missing in target catalog.",
                    'detail' => $rel,
                ];
            }
        }

        foreach ($previous->columns as $table => $prevCols) {
            if ($table === 'migrations' || ! isset($expected->columns[$table])) {
                continue;
            }
            $expCols = $expected->columns[$table];
            $expByName = [];
            foreach ($expCols as $pos => $col) {
                $expByName[$col['attname']] = ['pos' => $pos, 'col' => $col];
            }
            $prevNames = [];
            foreach ($prevCols as $pos => $prevCol) {
                $colName = (string) $prevCol['attname'];
                $prevNames[$colName] = true;
                if (! isset($expByName[$colName])) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_drop',
                        'message' => "Column '{$table}.{$colName}' from previous release was dropped in target catalog.",
                        'detail' => "{$table}.{$colName}",
                    ];

                    continue;
                }
                $expEntry = $expByName[$colName];
                $expCol = $expEntry['col'];
                if ($expEntry['pos'] !== $pos) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_column_order',
                        'message' => "Column '{$table}.{$colName}' changed position from {$pos} to {$expEntry['pos']}.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
                if (($prevCol['attnotnull'] ?? false) === false && ($expCol['attnotnull'] ?? false) === true) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_not_null',
                        'message' => "Existing nullable column '{$table}.{$colName}' became NOT NULL in target catalog.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
                $prevType = (string) ($prevCol['data_type'] ?? '');
                $expType = (string) ($expCol['data_type'] ?? '');
                if ($prevType !== $expType && ! $this->isSafeTypeWidening($prevType, $expType)) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_type_change',
                        'message' => "Column '{$table}.{$colName}' changed type incompatibly from '{$prevType}' to '{$expType}'.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
            }

            foreach ($expCols as $expCol) {
                $colName = (string) $expCol['attname'];
                if (! isset($prevNames[$colName]) && ($expCol['attnotnull'] ?? false) === true && ($expCol['default_expression'] ?? null) === null) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_not_null',
                        'message' => "New column '{$table}.{$colName}' on existing table is NOT NULL without DEFAULT.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
            }
        }
    }

    private function isSafeTypeWidening(string $from, string $to): bool
    {
        if ($from === 'smallint' && in_array($to, ['integer', 'bigint'], true)) {
            return true;
        }
        if ($from === 'integer' && $to === 'bigint') {
            return true;
        }
        if (str_starts_with($from, 'numeric(') && $to === 'numeric') {
            return true;
        }
        if (str_starts_with($from, 'character varying(') && $to === 'text') {
            return true;
        }
        if (str_starts_with($from, 'character varying(') && str_starts_with($to, 'character varying(')) {
            $fromLen = (int) substr($from, strlen('character varying('), -1);
            $toLen = (int) substr($to, strlen('character varying('), -1);

            return $fromLen > 0 && $toLen >= $fromLen;
        }

        return false;
    }
}
