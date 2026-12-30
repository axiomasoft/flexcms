<?php

declare(strict_types=1);

namespace FlexCMS\Schema\Analysis;

use FlexCMS\Schema\Data\SchemaCatalogSnapshot;
use FlexCMS\Schema\Data\SchemaPolicy;
use FlexCMS\Schema\Exceptions\SchemaPlanException;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaScope;

/**
 * Validates prefix ownership, set manifest metadata/paths, order-independent ALTER/INDEX ownership,
 * and rejects targets that are unknown or created later in the plan without a prior catalog.
 */
final readonly class PlanIndexValidator
{
    /**
     * @param  array<string, string>  $ownerPrefixes  package => prefix (e.g. 'studio/pickup' => 'cst')
     * @return array<string, string> prefix => package
     */
    public function validateOwnerPrefixes(array $ownerPrefixes): array
    {
        $byPrefix = [];
        foreach ($ownerPrefixes as $owner => $prefix) {
            if (strlen($prefix) < 2 || strlen($prefix) > 3 || ! ctype_lower($prefix)) {
                throw new SchemaPlanException(
                    'invalid_prefix',
                    "Table prefix '{$prefix}' for '{$owner}' must be 2 or 3 lowercase ASCII letters.",
                    ['owner' => $owner, 'prefix' => $prefix],
                );
            }
            if (isset($byPrefix[$prefix]) && $byPrefix[$prefix] !== $owner) {
                throw new SchemaPlanException(
                    'prefix_conflict',
                    "Table prefix '{$prefix}' is claimed by both '{$byPrefix[$prefix]}' and '{$owner}'.",
                    ['prefix' => $prefix, 'first' => $byPrefix[$prefix], 'second' => $owner],
                );
            }
            $byPrefix[$prefix] = $owner;
        }
        ksort($byPrefix, SORT_STRING);

        return $byPrefix;
    }

    public function validateSetBasics(SchemaSet $set, string $connection, SchemaPolicy $policy): void
    {
        if (! in_array('pgsql', $set->drivers, true)) {
            throw new SchemaPlanException(
                'unsupported_driver',
                "SchemaSet '{$set->id()}' does not declare pgsql driver support.",
                ['setId' => $set->id(), 'drivers' => $set->drivers],
            );
        }

        if ($set->scope === SchemaScope::Dedicated) {
            if ($set->connection !== $connection) {
                throw new SchemaPlanException(
                    'connection_mismatch',
                    "Dedicated SchemaSet '{$set->id()}' targets connection '{$set->connection}', not '{$connection}'.",
                    ['setId' => $set->id(), 'expected' => $set->connection, 'actual' => $connection],
                );
            }
        } elseif ($set->connection !== null && $set->connection !== $connection) {
            throw new SchemaPlanException(
                'connection_mismatch',
                "SchemaSet '{$set->id()}' targets connection '{$set->connection}', not '{$connection}'.",
                ['setId' => $set->id(), 'expected' => $set->connection, 'actual' => $connection],
            );
        }

        if ($policy->expectedSets !== []) {
            $spec = $policy->expectedSets[$set->id()] ?? null;
            if (! is_array($spec)) {
                throw new SchemaPlanException(
                    'set_metadata_mismatch',
                    "SchemaSet '{$set->id()}' is missing from release manifest sets metadata.",
                    ['setId' => $set->id()],
                );
            }
            $expectedPrereqs = is_array($spec['prerequisiteSets'] ?? null) ? array_values($spec['prerequisiteSets']) : [];
            $actualPrereqs = $set->prerequisiteSets;
            sort($expectedPrereqs, SORT_STRING);
            sort($actualPrereqs, SORT_STRING);

            if (
                ($spec['package'] ?? null) !== $set->package
                || ($spec['name'] ?? null) !== $set->name
                || ($spec['version'] ?? null) !== $set->version
                || ($spec['scope'] ?? null) !== $set->scope->value
                || ($spec['lifecycle'] ?? null) !== $set->lifecycle->value
                || $expectedPrereqs !== $actualPrereqs
            ) {
                throw new SchemaPlanException(
                    'set_metadata_mismatch',
                    "SchemaSet '{$set->id()}' runtime metadata does not match approved release manifest.",
                    [
                        'setId' => $set->id(),
                        'expected' => [
                            'package' => $spec['package'] ?? null,
                            'name' => $spec['name'] ?? null,
                            'version' => $spec['version'] ?? null,
                            'scope' => $spec['scope'] ?? null,
                            'lifecycle' => $spec['lifecycle'] ?? null,
                            'prerequisiteSets' => $expectedPrereqs,
                        ],
                        'actual' => [
                            'package' => $set->package,
                            'name' => $set->name,
                            'version' => $set->version,
                            'scope' => $set->scope->value,
                            'lifecycle' => $set->lifecycle->value,
                            'prerequisiteSets' => $actualPrereqs,
                        ],
                    ],
                );
            }
        }

        $realDir = realpath($set->path);
        if ($realDir === false || ! is_dir($realDir)) {
            throw new SchemaPlanException(
                'untrusted_path',
                "SchemaSet '{$set->id()}' migration path '{$set->path}' does not resolve to an existing directory.",
                ['setId' => $set->id(), 'path' => $set->path],
            );
        }

        if (isset($policy->trustedRoots[$set->package])) {
            $trustedRoot = realpath($policy->trustedRoots[$set->package]);
            if ($trustedRoot === false || ($realDir !== $trustedRoot && ! str_starts_with($realDir, $trustedRoot.DIRECTORY_SEPARATOR))) {
                throw new SchemaPlanException(
                    'untrusted_path',
                    "SchemaSet '{$set->id()}' resolved directory '{$realDir}' escapes trusted package root '{$trustedRoot}'.",
                    ['setId' => $set->id(), 'realDir' => $realDir, 'trustedRoot' => $trustedRoot],
                );
            }
        } elseif ($policy->trustedRoots !== []) {
            throw new SchemaPlanException(
                'unknown_owner',
                "SchemaSet '{$set->id()}' package '{$set->package}' has no trusted root in release manifest.",
                ['setId' => $set->id(), 'owner' => $set->package],
            );
        }
    }

    /**
     * Pass 2: rejects cross-set foreign ALTERs, index/table name collisions, and foreign-table indexes.
     *
     * @param  list<array<string, mixed>>  $migrations
     * @param  array<string, string>  $tableOwners
     */
    public function assertOwnership(array $migrations, array $tableOwners): void
    {
        foreach ($migrations as $mig) {
            foreach ($mig['alteredTables'] as $table) {
                if (isset($tableOwners[$table]) && $tableOwners[$table] !== $mig['setId']) {
                    throw new SchemaPlanException(
                        'foreign_table_alter',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' alters table '{$table}' owned by '{$tableOwners[$table]}'.",
                        ['migration' => $mig['migration'], 'table' => $table, 'owner' => $tableOwners[$table], 'alteringSet' => $mig['setId']],
                    );
                }
            }
            foreach ($mig['indexes'] as $idxSpec) {
                $idxName = $idxSpec['name'];
                $table = $idxSpec['table'];
                if (isset($tableOwners[$idxName])) {
                    throw new SchemaPlanException(
                        'duplicate_index',
                        "Physical index '{$idxName}' in '{$mig['setId']}' collides with physical table owned by '{$tableOwners[$idxName]}'.",
                        ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'tableOwner' => $tableOwners[$idxName], 'setId' => $mig['setId']],
                    );
                }
                if (isset($tableOwners[$table]) && $tableOwners[$table] !== $mig['setId']) {
                    throw new SchemaPlanException(
                        'foreign_index_target',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' creates index '{$idxName}' on table '{$table}' owned by '{$tableOwners[$table]}'.",
                        ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'owner' => $tableOwners[$table], 'indexingSet' => $mig['setId']],
                    );
                }
            }
        }
    }

    /**
     * Pass 2b: rejects ALTER or INDEX targeting an unknown table or a table created later in the same plan.
     *
     * @param  list<array<string, mixed>>  $migrations
     * @param  array<string, string>  $tableOwners
     * @param  array<string, int>  $tableCreatedAtIndex
     */
    public function assertTargetOrdering(
        array $migrations,
        array $tableOwners,
        array $tableCreatedAtIndex,
        ?SchemaCatalogSnapshot $previousCatalog,
    ): void {
        foreach ($migrations as $migIdx => $mig) {
            foreach ($mig['alteredTables'] as $table) {
                $existsInPrev = $previousCatalog instanceof SchemaCatalogSnapshot && isset($previousCatalog->relations[$table]);
                if (! isset($tableOwners[$table])) {
                    if (! $existsInPrev) {
                        throw new SchemaPlanException(
                            'unknown_alter_target',
                            "Migration '{$mig['migration']}' in '{$mig['setId']}' alters unknown table '{$table}'.",
                            ['migration' => $mig['migration'], 'table' => $table, 'setId' => $mig['setId']],
                        );
                    }
                } elseif (! $existsInPrev && ($tableCreatedAtIndex[$table] ?? PHP_INT_MAX) > $migIdx) {
                    throw new SchemaPlanException(
                        'unknown_alter_target',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' alters table '{$table}' before its creating migration.",
                        ['migration' => $mig['migration'], 'table' => $table, 'setId' => $mig['setId']],
                    );
                }
            }
            foreach ($mig['indexes'] as $idxSpec) {
                $idxName = $idxSpec['name'];
                $table = $idxSpec['table'];
                $existsInPrev = $previousCatalog instanceof SchemaCatalogSnapshot && isset($previousCatalog->relations[$table]);
                if (! isset($tableOwners[$table])) {
                    if (! $existsInPrev) {
                        throw new SchemaPlanException(
                            'unknown_index_target',
                            "Migration '{$mig['migration']}' in '{$mig['setId']}' creates index '{$idxName}' on unknown table '{$table}'.",
                            ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'setId' => $mig['setId']],
                        );
                    }
                } elseif (! $existsInPrev && ($tableCreatedAtIndex[$table] ?? PHP_INT_MAX) > $migIdx) {
                    throw new SchemaPlanException(
                        'unknown_index_target',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' creates index '{$idxName}' on table '{$table}' before its creating migration.",
                        ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'setId' => $mig['setId']],
                    );
                }
            }
        }
    }
}
