<?php

declare(strict_types=1);

namespace FlexCMS\Schema\Introspection;

use FlexCMS\Schema\Data\SchemaCatalogSnapshot;
use FlexCMS\Schema\Data\SchemaDiff;
use FlexCMS\Schema\Data\SchemaPlan;

/**
 * Pure snapshot comparator and 5-row state matrix classifier for PostgreSQL catalog snapshots.
 */
final readonly class CatalogSnapshotDiffer
{
    /**
     * Evaluates diffs against the appropriate baseline (previous, intermediate prefix, or expected final catalog)
     * and classifies the 5-row state matrix plus baseline_missing.
     *
     * @param  list<string>  $plannedMigrations
     * @param  list<string>  $journalApplied
     * @param  list<string>  $journalPending
     * @param  list<string>  $journalUnknown
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     */
    public function evaluateAndClassifyState(
        SchemaCatalogSnapshot $snapshot,
        SchemaPlan $plan,
        array $plannedMigrations,
        array $journalApplied,
        array $journalPending,
        array $journalUnknown,
        array &$missing,
        array &$extra,
        array &$changed,
        array &$ownerMismatch,
    ): string {
        if ($snapshot->journalDuplicates !== [] || $journalUnknown !== [] || $changed !== []) {
            return SchemaDiff::STATE_STRUCTURE_MISMATCH;
        }

        $actualTables = $snapshot->schemaTables();
        $actualTableSet = array_fill_keys($actualTables, true);
        $plannedTables = array_keys($plan->tableOwners);
        sort($plannedTables, SORT_STRING);

        if ($journalApplied === []) {
            if ($plan->previousCatalog instanceof SchemaCatalogSnapshot) {
                if (hash_equals($plan->previousCatalog->catalogDigest, $snapshot->catalogDigest)) {
                    return SchemaDiff::STATE_BEFORE_CLEAN;
                }
                if ($plan->expectedCatalog instanceof SchemaCatalogSnapshot && hash_equals($plan->expectedCatalog->catalogDigest, $snapshot->catalogDigest)) {
                    return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
                }
                $this->diffCatalogs($snapshot, $plan->previousCatalog, $plan->tableOwners, $missing, $extra, $changed, $ownerMismatch);

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            $existingPlanned = [];
            foreach ($plannedTables as $tbl) {
                if (isset($actualTableSet[$tbl])) {
                    $existingPlanned[] = $tbl;
                    $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $plan->tableOwners[$tbl] ?? null];
                }
            }
            if ($existingPlanned !== []) {
                return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
            }

            if ($actualTables !== []) {
                foreach ($actualTables as $tbl) {
                    $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => null];
                }

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            return SchemaDiff::STATE_BEFORE_CLEAN;
        }

        if ($journalPending === []) {
            if (! $plan->expectedCatalog instanceof SchemaCatalogSnapshot) {
                foreach ($plannedTables as $tbl) {
                    if (! isset($actualTableSet[$tbl])) {
                        $missing[] = [
                            'kind' => 'relation',
                            'name' => $tbl,
                            'setId' => $plan->tableOwners[$tbl] ?? null,
                        ];
                    }
                }
                if ($missing !== []) {
                    return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                }

                return SchemaDiff::STATE_BASELINE_MISSING;
            }

            $this->diffCatalogs($snapshot, $plan->expectedCatalog, $plan->tableOwners, $missing, $extra, $changed, $ownerMismatch);

            if ($ownerMismatch !== [] || $changed !== [] || $extra !== []) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if ($missing !== []) {
                foreach ($missing as $item) {
                    if (($item['kind'] ?? '') === 'relation') {
                        return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                    }
                }

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if (! hash_equals($plan->expectedCatalog->catalogDigest, $snapshot->catalogDigest)) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            return SchemaDiff::STATE_APPLIED_CLEAN;
        }

        $sortedApplied = $journalApplied;
        sort($sortedApplied, SORT_STRING);
        $prefixKey = hash('sha256', json_encode($sortedApplied, JSON_THROW_ON_ERROR));
        $prevMatchesPrefix = false;
        if ($plan->previousCatalog instanceof SchemaCatalogSnapshot) {
            $prevNames = $plan->previousCatalog->appliedMigrationNames();
            sort($prevNames, SORT_STRING);
            $prevMatchesPrefix = $prevNames === $sortedApplied;
        }
        if (! $prevMatchesPrefix && array_slice($plannedMigrations, 0, count($journalApplied)) !== $journalApplied) {
            return SchemaDiff::STATE_STRUCTURE_MISMATCH;
        }
        $prefixExpected = $plan->intermediateCatalogs[$prefixKey]
            ?? ($prevMatchesPrefix ? $plan->previousCatalog : null);

        if ($prefixExpected !== null) {
            $this->diffCatalogs($snapshot, $prefixExpected, $plan->tableOwners, $missing, $extra, $changed, $ownerMismatch);

            if ($ownerMismatch !== [] || $changed !== [] || $extra !== []) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if ($missing !== []) {
                foreach ($missing as $item) {
                    if (($item['kind'] ?? '') === 'relation') {
                        return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                    }
                }

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
            if (! hash_equals($prefixExpected->catalogDigest, $snapshot->catalogDigest)) {
                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }

            return SchemaDiff::STATE_PARTIAL_PREFIX;
        }

        $appliedSet = array_fill_keys($journalApplied, true);
        $expectedAppliedTables = [];
        foreach ($plan->migrations as $m) {
            $isApplied = isset($appliedSet[$m['migration']]);
            foreach ($m['tables'] as $tbl) {
                if ($isApplied) {
                    $expectedAppliedTables[$tbl] = true;
                    if (! isset($actualTableSet[$tbl])) {
                        $missing[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $m['setId']];

                        return SchemaDiff::STATE_JOURNAL_WITHOUT_SCHEMA;
                    }
                } elseif (isset($actualTableSet[$tbl])) {
                    $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $m['setId']];

                    return SchemaDiff::STATE_SCHEMA_WITHOUT_JOURNAL;
                }
            }
        }
        foreach ($actualTables as $tbl) {
            if (! isset($expectedAppliedTables[$tbl])) {
                $extra[] = ['kind' => 'relation', 'name' => $tbl, 'setId' => $plan->tableOwners[$tbl] ?? null];

                return SchemaDiff::STATE_STRUCTURE_MISMATCH;
            }
        }

        if ($plan->intermediateCatalogs !== []) {
            return SchemaDiff::STATE_STRUCTURE_MISMATCH;
        }

        return SchemaDiff::STATE_BASELINE_MISSING;
    }

    /**
     * @param  array<string, string>  $tableOwners
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     */
    public function diffCatalogs(
        SchemaCatalogSnapshot $actual,
        SchemaCatalogSnapshot $expected,
        array $tableOwners,
        array &$missing,
        array &$extra,
        array &$changed,
        array &$ownerMismatch,
    ): void {
        foreach ($expected->relations as $name => $expMeta) {
            if (! isset($actual->relations[$name])) {
                $missing[] = ['kind' => 'relation', 'name' => $name, 'setId' => $tableOwners[$name] ?? null];

                continue;
            }
            $actMeta = $actual->relations[$name];
            if ($actMeta['role_name'] !== $expMeta['role_name']) {
                $ownerMismatch[] = [
                    'kind' => 'relation_owner',
                    'name' => $name,
                    'setId' => $tableOwners[$name] ?? null,
                    'expected' => $expMeta['role_name'],
                    'actual' => $actMeta['role_name'],
                ];
            }
            if ($actMeta !== $expMeta && $actMeta['role_name'] === $expMeta['role_name']) {
                $changed[] = [
                    'kind' => 'relation',
                    'name' => $name,
                    'setId' => $tableOwners[$name] ?? null,
                    'expected' => $expMeta,
                    'actual' => $actMeta,
                ];
            }
        }
        foreach ($actual->relations as $name => $actMeta) {
            if (! isset($expected->relations[$name])) {
                $extra[] = ['kind' => 'relation', 'name' => $name, 'setId' => $tableOwners[$name] ?? null];
            }
        }

        $allTables = array_values(array_unique([...array_keys($expected->columns), ...array_keys($actual->columns)]));
        sort($allTables, SORT_STRING);
        foreach ($allTables as $table) {
            $expCols = $expected->columns[$table] ?? [];
            $actCols = $actual->columns[$table] ?? [];
            $expByName = [];
            foreach ($expCols as $pos => $col) {
                $expByName[$col['attname']] = ['pos' => $pos, 'col' => $col];
            }
            $actByName = [];
            foreach ($actCols as $pos => $col) {
                $actByName[$col['attname']] = ['pos' => $pos, 'col' => $col];
            }

            foreach ($expCols as $pos => $expCol) {
                $colName = $expCol['attname'];
                if (! isset($actByName[$colName])) {
                    $missing[] = [
                        'kind' => 'column',
                        'table' => $table,
                        'name' => "{$table}.{$colName}",
                        'setId' => $tableOwners[$table] ?? null,
                    ];

                    continue;
                }
                if ($actByName[$colName]['col'] !== $expCol || $actByName[$colName]['pos'] !== $pos) {
                    $changed[] = [
                        'kind' => 'column',
                        'table' => $table,
                        'name' => "{$table}.{$colName}",
                        'setId' => $tableOwners[$table] ?? null,
                        'expectedPos' => $pos,
                        'actualPos' => $actByName[$colName]['pos'],
                        'expected' => $expCol,
                        'actual' => $actByName[$colName]['col'],
                    ];
                }
            }
            foreach ($actCols as $actCol) {
                $colName = $actCol['attname'];
                if (! isset($expByName[$colName])) {
                    $extra[] = [
                        'kind' => 'column',
                        'table' => $table,
                        'name' => "{$table}.{$colName}",
                        'setId' => $tableOwners[$table] ?? null,
                    ];
                }
            }
        }

        foreach ([
            'constraint' => [$actual->constraints, $expected->constraints],
            'index' => [$actual->indexes, $expected->indexes],
            'trigger' => [$actual->triggers, $expected->triggers],
        ] as $kind => [$actMap, $expMap]) {
            $tables = array_values(array_unique([...array_keys($expMap), ...array_keys($actMap)]));
            sort($tables, SORT_STRING);
            foreach ($tables as $table) {
                $expItems = $expMap[$table] ?? [];
                $actItems = $actMap[$table] ?? [];
                foreach ($expItems as $itemName => $expDef) {
                    if (! isset($actItems[$itemName])) {
                        $missing[] = [
                            'kind' => $kind,
                            'table' => $table,
                            'name' => $itemName,
                            'setId' => $tableOwners[$table] ?? null,
                        ];
                    } elseif ($actItems[$itemName] !== $expDef) {
                        $changed[] = [
                            'kind' => $kind,
                            'table' => $table,
                            'name' => $itemName,
                            'setId' => $tableOwners[$table] ?? null,
                            'expected' => $expDef,
                            'actual' => $actItems[$itemName],
                        ];
                    }
                }
                foreach ($actItems as $itemName => $actDef) {
                    if (! isset($expItems[$itemName])) {
                        $extra[] = [
                            'kind' => $kind,
                            'table' => $table,
                            'name' => $itemName,
                            'setId' => $tableOwners[$table] ?? null,
                        ];
                    }
                }
            }
        }

        foreach ($expected->functions as $sig => $expFn) {
            if (! isset($actual->functions[$sig])) {
                $missing[] = ['kind' => 'function', 'name' => $sig, 'setId' => null];
            } elseif ($actual->functions[$sig]['role_name'] !== $expFn['role_name']) {
                $ownerMismatch[] = [
                    'kind' => 'function_owner',
                    'name' => $sig,
                    'expected' => $expFn['role_name'],
                    'actual' => $actual->functions[$sig]['role_name'],
                ];
            } elseif ($actual->functions[$sig] !== $expFn) {
                $changed[] = [
                    'kind' => 'function',
                    'name' => $sig,
                    'expected' => $expFn,
                    'actual' => $actual->functions[$sig],
                ];
            }
        }
        foreach ($actual->functions as $sig => $actFn) {
            if (! isset($expected->functions[$sig])) {
                $extra[] = ['kind' => 'function', 'name' => $sig, 'setId' => null];
            }
        }

        $expMod = [];
        foreach ($expected->moduleRecords as $rec) {
            $expMod[$rec['record_type'].':'.$rec['reference']] = $rec['module_name'];
        }
        $actMod = [];
        foreach ($actual->moduleRecords as $rec) {
            $actMod[$rec['record_type'].':'.$rec['reference']] = $rec['module_name'];
        }
        foreach ($expMod as $key => $expOwner) {
            if (! isset($actMod[$key])) {
                $ownerMismatch[] = ['kind' => 'mod_record_missing', 'name' => $key, 'expected' => $expOwner, 'actual' => null];
            } elseif ($actMod[$key] !== $expOwner) {
                $ownerMismatch[] = ['kind' => 'mod_record_owner', 'name' => $key, 'expected' => $expOwner, 'actual' => $actMod[$key]];
            }
        }
        foreach ($actMod as $key => $actOwner) {
            if (! isset($expMod[$key])) {
                $ownerMismatch[] = ['kind' => 'mod_record_extra', 'name' => $key, 'expected' => null, 'actual' => $actOwner];
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     * @return ?array<string, mixed>
     */
    public function pickFirstDifference(array $missing, array $extra, array $changed, array $ownerMismatch): ?array
    {
        if ($extra !== []) {
            return ['category' => 'extra', ...$extra[0]];
        }
        if ($missing !== []) {
            return ['category' => 'missing', ...$missing[0]];
        }
        if ($changed !== []) {
            return ['category' => 'changed', ...$changed[0]];
        }
        if ($ownerMismatch !== []) {
            return ['category' => 'ownerMismatch', ...$ownerMismatch[0]];
        }

        return null;
    }
}
