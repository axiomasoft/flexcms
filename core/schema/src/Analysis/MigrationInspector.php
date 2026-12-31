<?php

declare(strict_types=1);

namespace Flex\Schema\Analysis;

use Flex\Schema\Contracts\VendorMigrationResolver;
use Flex\Schema\Data\SchemaPolicy;
use Flex\Schema\Exceptions\SchemaPlanException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Packman\Schema\Data\Compiler\ConstraintNames;
use Packman\Schema\Data\Migration\SchemaSet;

/**
 * Inspects migration files belonging to a SchemaSet: verifies trusted paths, manifest SHA-256 hashes,
 * static analysis invariants, physical table/index prefixes, and ownership uniqueness.
 */
final readonly class MigrationInspector
{
    public function __construct(
        private Repository $config,
        private SchemaPolicy $policy,
        private MigrationStaticAnalyzer $analyzer,
    ) {}

    /**
     * @param  array<string, string>  $prefixOwners
     * @param  array<string, string>  $seenMigrationNames
     * @param  array<string, string>  $tableOwners
     * @param  array<string, string>  $indexOwners
     * @param  array<string, int>  $tableCreatedAtIndex
     * @param  list<array<string, mixed>>  $migrations
     * @param  list<array{migration: string, setId: string, code: string, message: string, detail?: string}>  $compatibilityIssues
     */
    public function inspectSet(
        SchemaSet $set,
        string $connection,
        array $prefixOwners,
        array &$seenMigrationNames,
        array &$tableOwners,
        array &$indexOwners,
        array &$tableCreatedAtIndex,
        array &$migrations,
        array &$compatibilityIssues,
    ): void {
        $realDir = realpath($set->path);
        assert(is_string($realDir));
        $files = glob($realDir.'/*.php');
        if ($files === false) {
            $files = [];
        }
        sort($files, SORT_STRING);

        $trustedRoot = isset($this->policy->trustedRoots[$set->package])
            ? realpath($this->policy->trustedRoots[$set->package])
            : null;

        /** @var array<string, array<string, mixed>> $expectedMigrations */
        $expectedMigrations = [];
        $hasExpectedSetSpec = isset($this->policy->expectedSets[$set->id()]['migrations'])
            && is_array($this->policy->expectedSets[$set->id()]['migrations']);
        if ($hasExpectedSetSpec) {
            foreach ($this->policy->expectedSets[$set->id()]['migrations'] as $em) {
                if (is_array($em) && isset($em['migration']) && is_string($em['migration'])) {
                    $expectedMigrations[$em['migration']] = $em;
                }
            }
        }

        $actualNamesInSet = [];

        foreach ($files as $file) {
            if (is_link($file)) {
                throw new SchemaPlanException(
                    'untrusted_path',
                    "Migration file '{$file}' in '{$set->id()}' must not be a symlink.",
                    ['setId' => $set->id(), 'file' => $file],
                );
            }
            $realFile = realpath($file);
            if ($realFile === false || ($trustedRoot !== null && $trustedRoot !== false && ! str_starts_with($realFile, $trustedRoot.DIRECTORY_SEPARATOR))) {
                throw new SchemaPlanException(
                    'untrusted_path',
                    "Migration file '{$file}' in '{$set->id()}' escapes trusted root.",
                    ['setId' => $set->id(), 'file' => $file],
                );
            }

            $name = basename($realFile, '.php');
            $actualNamesInSet[$name] = true;

            if ($hasExpectedSetSpec && ! isset($expectedMigrations[$name])) {
                throw new SchemaPlanException(
                    'unexpected_migration_file',
                    "Unexpected migration file '{$name}' found in '{$set->id()}' directory '{$realDir}'.",
                    ['setId' => $set->id(), 'migration' => $name, 'path' => $realFile],
                );
            }

            if (isset($seenMigrationNames[$name])) {
                throw new SchemaPlanException(
                    'duplicate_migration_name',
                    "Migration filename '{$name}' appears in both '{$seenMigrationNames[$name]}' and '{$set->id()}' on connection '{$connection}'.",
                    ['migration' => $name, 'first' => $seenMigrationNames[$name], 'second' => $set->id()],
                );
            }
            $seenMigrationNames[$name] = $set->id();

            $sha256 = hash_file('sha256', $realFile);
            if ($sha256 === false) {
                throw new SchemaPlanException('unreadable_migration', "Unable to hash migration '{$realFile}'.");
            }

            $manifestEntry = $expectedMigrations[$name] ?? null;
            $manifestHashVerified = false;
            if ($manifestEntry !== null && isset($manifestEntry['sha256']) && is_string($manifestEntry['sha256'])) {
                if (! hash_equals($manifestEntry['sha256'], $sha256)) {
                    throw new SchemaPlanException(
                        'migration_hash_mismatch',
                        "Migration '{$name}' in '{$set->id()}' does not match release manifest SHA-256: expected '{$manifestEntry['sha256']}', got '{$sha256}'.",
                        ['migration' => $name, 'setId' => $set->id(), 'expected' => $manifestEntry['sha256'], 'actual' => $sha256],
                    );
                }
                $manifestHashVerified = true;
            }

            if (isset($this->policy->frozenMigrationHashes[$name]) && ! hash_equals($this->policy->frozenMigrationHashes[$name], $sha256)) {
                throw new SchemaPlanException(
                    'migration_hash_mismatch',
                    "Applied migration '{$name}' bytes changed: expected SHA-256 '{$this->policy->frozenMigrationHashes[$name]}', got '{$sha256}'.",
                    [
                        'migration' => $name,
                        'expected' => $this->policy->frozenMigrationHashes[$name],
                        'actual' => $sha256,
                    ],
                );
            }

            $analysis = $this->analyzer->analyzeFile($realFile);

            /** @var list<string> $approvedCompatibility */
            $approvedCompatibility = ($manifestHashVerified && is_array($manifestEntry['approvedCompatibility'] ?? null))
                ? array_values($manifestEntry['approvedCompatibility'])
                : [];

            if ($analysis['unrecognizedEffects'] !== [] && ! $manifestHashVerified) {
                throw new SchemaPlanException(
                    'unconfirmed_ddl_effect',
                    "Migration '{$name}' in '{$set->id()}' contains unrecognized or delegated DDL (".implode(', ', $analysis['unrecognizedEffects']).') without a verified release manifest entry.',
                    ['migration' => $name, 'setId' => $set->id(), 'effects' => $analysis['unrecognizedEffects']],
                );
            }

            foreach ($analysis['issues'] as $issue) {
                $code = $issue['code'];
                if (in_array($code, [
                    'concurrent_index_forbidden',
                    'unsupported_index_type',
                    'non_transactional_migration',
                    'explicit_transaction_control',
                    'connection_mismatch',
                    'unreadable_migration',
                ], true)) {
                    throw new SchemaPlanException(
                        $code,
                        "Migration '{$name}' in '{$set->id()}': {$issue['message']}",
                        ['migration' => $name, 'setId' => $set->id(), 'detail' => $issue['detail'] ?? null],
                    );
                }

                if (in_array($code, $approvedCompatibility, true)) {
                    continue;
                }

                $compatibilityIssues[] = [
                    'migration' => $name,
                    'setId' => $set->id(),
                    'code' => $code,
                    'message' => $issue['message'],
                    'detail' => $issue['detail'] ?? '',
                ];
            }

            if ($analysis['declaredConnection'] !== null && $analysis['declaredConnection'] !== $connection) {
                throw new SchemaPlanException(
                    'connection_mismatch',
                    "Migration '{$name}' hardcodes getConnection() = '{$analysis['declaredConnection']}', expected '{$connection}'.",
                    ['migration' => $name, 'declared' => $analysis['declaredConnection'], 'expected' => $connection],
                );
            }

            /** @var array<string, mixed>|null $manifestEntry */
            $physicalCreated = $this->resolveCreatedTables(
                $analysis,
                $manifestHashVerified,
                $manifestEntry,
                $set,
                $name,
                $prefixOwners,
                $tableOwners,
                $tableCreatedAtIndex,
                count($migrations),
            );

            $physicalAltered = $this->resolveAlteredTables(
                $analysis,
                $manifestHashVerified,
                $manifestEntry,
                $physicalCreated,
                $set,
                $name,
                $prefixOwners,
            );

            $physicalIndexes = $this->resolveCreatedIndexes(
                $analysis,
                $manifestHashVerified,
                $manifestEntry,
                $set,
                $name,
                $prefixOwners,
                $indexOwners,
            );

            $migrations[] = [
                'connection' => $connection,
                'scope' => $set->scope->value,
                'lifecycle' => $set->lifecycle->value,
                'setId' => $set->id(),
                'setVersion' => $set->version,
                'owner' => $set->package,
                'requiresSets' => $set->prerequisiteSets,
                'migration' => $name,
                'path' => $realFile,
                'sha256' => $sha256,
                'tables' => $physicalCreated,
                'alteredTables' => $physicalAltered,
                'indexes' => $physicalIndexes,
                'hasTablesFalse' => $analysis['hasTablesFalse'],
            ];
        }

        if ($hasExpectedSetSpec) {
            foreach ($expectedMigrations as $expectedName => $_meta) {
                if (! isset($actualNamesInSet[$expectedName])) {
                    throw new SchemaPlanException(
                        'missing_migration_file',
                        "Expected migration file '{$expectedName}' is missing from '{$set->id()}' directory '{$realDir}'.",
                        ['setId' => $set->id(), 'migration' => $expectedName, 'directory' => $realDir],
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $analysis
     * @param  ?array<string, mixed>  $manifestEntry
     * @param  array<string, string>  $prefixOwners
     * @param  array<string, string>  $tableOwners
     * @param  array<string, int>  $tableCreatedAtIndex
     * @return list<string>
     */
    private function resolveCreatedTables(
        array $analysis,
        bool $manifestHashVerified,
        ?array $manifestEntry,
        SchemaSet $set,
        string $name,
        array $prefixOwners,
        array &$tableOwners,
        array &$tableCreatedAtIndex,
        int $nextMigrationIndex,
    ): array {
        $rawCreated = [];
        foreach ($analysis['createdTables'] as $logical) {
            $rawCreated[] = $this->resolvePhysicalTableName($logical, $analysis['extendsClass'], $analysis['hasTablesFalse']);
        }
        if ($manifestHashVerified && is_array($manifestEntry['tables'] ?? null)) {
            foreach ($manifestEntry['tables'] as $manifestTable) {
                if (is_string($manifestTable) && ! in_array($manifestTable, $rawCreated, true)) {
                    $rawCreated[] = $manifestTable;
                }
            }
        }

        $physicalCreated = [];
        foreach ($rawCreated as $table) {
            $this->assertPhysicalTableAllowed($table, $set, $name, $prefixOwners);
            if (isset($tableOwners[$table])) {
                throw new SchemaPlanException(
                    'duplicate_table',
                    "Physical table '{$table}' is created more than once (first by '{$tableOwners[$table]}', again by '{$set->id()}' in '{$name}').",
                    ['table' => $table, 'first' => $tableOwners[$table], 'second' => $set->id(), 'migration' => $name],
                );
            }
            $tableOwners[$table] = $set->id();
            $tableCreatedAtIndex[$table] = $nextMigrationIndex;
            $physicalCreated[] = $table;
        }

        return $physicalCreated;
    }

    /**
     * @param  array<string, mixed>  $analysis
     * @param  ?array<string, mixed>  $manifestEntry
     * @param  list<string>  $physicalCreated
     * @param  array<string, string>  $prefixOwners
     * @return list<string>
     */
    private function resolveAlteredTables(
        array $analysis,
        bool $manifestHashVerified,
        ?array $manifestEntry,
        array $physicalCreated,
        SchemaSet $set,
        string $name,
        array $prefixOwners,
    ): array {
        $rawAltered = [];
        foreach ($analysis['alteredTables'] as $logical) {
            $tbl = $this->resolvePhysicalTableName($logical, $analysis['extendsClass'], $analysis['hasTablesFalse']);
            if (! in_array($tbl, $physicalCreated, true) && ! in_array($tbl, $rawAltered, true)) {
                $rawAltered[] = $tbl;
            }
        }
        if ($manifestHashVerified && is_array($manifestEntry['alteredTables'] ?? null)) {
            foreach ($manifestEntry['alteredTables'] as $manifestAltered) {
                if (is_string($manifestAltered) && ! in_array($manifestAltered, $physicalCreated, true) && ! in_array($manifestAltered, $rawAltered, true)) {
                    $rawAltered[] = $manifestAltered;
                }
            }
        }

        $physicalAltered = [];
        foreach ($rawAltered as $table) {
            $this->assertPhysicalTableAllowed($table, $set, $name, $prefixOwners);
            $physicalAltered[] = $table;
        }

        return $physicalAltered;
    }

    /**
     * @param  array<string, mixed>  $analysis
     * @param  ?array<string, mixed>  $manifestEntry
     * @param  array<string, string>  $prefixOwners
     * @param  array<string, string>  $indexOwners
     * @return list<array{name: string, table: string, owner: string}>
     */
    private function resolveCreatedIndexes(
        array $analysis,
        bool $manifestHashVerified,
        ?array $manifestEntry,
        SchemaSet $set,
        string $name,
        array $prefixOwners,
        array &$indexOwners,
    ): array {
        $rawIndexes = [];
        $seenIndexPairs = [];
        foreach ($analysis['createdIndexes'] as $idxEntry) {
            $rawTbl = (string) $idxEntry['table'];
            $idxName = (string) $idxEntry['name'];
            $tbl = $this->resolvePhysicalTableName($rawTbl, $analysis['extendsClass'], $analysis['hasTablesFalse']);
            if ($tbl !== $rawTbl && str_starts_with($idxName, $rawTbl.'_')) {
                $idxName = $this->resolvePhysicalTableName($idxName, $analysis['extendsClass'], $analysis['hasTablesFalse']);
            }
            $rawIndexes[] = ['name' => $idxName, 'table' => $tbl, 'replaces' => ($idxEntry['replaces'] ?? false) === true];
            $seenIndexPairs[$idxName."\0".$tbl] = true;
        }
        if ($manifestHashVerified && is_array($manifestEntry['indexes'] ?? null)) {
            foreach ($manifestEntry['indexes'] as $manifestIdx) {
                if (
                    is_array($manifestIdx)
                    && is_string($manifestIdx['name'] ?? null)
                    && is_string($manifestIdx['table'] ?? null)
                ) {
                    $pairKey = $manifestIdx['name']."\0".$manifestIdx['table'];
                    if (! isset($seenIndexPairs[$pairKey])) {
                        $rawIndexes[] = ['name' => $manifestIdx['name'], 'table' => $manifestIdx['table'], 'replaces' => false];
                        $seenIndexPairs[$pairKey] = true;
                    }
                }
            }
        }

        $physicalIndexes = [];
        foreach ($rawIndexes as $idxEntry) {
            $idxName = $idxEntry['name'];
            $tbl = $idxEntry['table'];
            if (strlen($idxName) > ConstraintNames::MAX_IDENTIFIER) {
                throw new SchemaPlanException(
                    'identifier_too_long',
                    "Physical index '{$idxName}' in '{$name}' exceeds PostgreSQL 63-byte identifier limit.",
                    ['index' => $idxName, 'table' => $tbl, 'length' => strlen($idxName)],
                );
            }
            $this->assertPhysicalTableAllowed($tbl, $set, $name, $prefixOwners);
            // A migration may rebuild an index of its own set that it dropped first.
            if (isset($indexOwners[$idxName]) && (! $idxEntry['replaces'] || $indexOwners[$idxName] !== $set->id())) {
                throw new SchemaPlanException(
                    'duplicate_index',
                    "Physical index '{$idxName}' is created more than once (first by '{$indexOwners[$idxName]}', again by '{$set->id()}' in '{$name}').",
                    ['index' => $idxName, 'table' => $tbl, 'first' => $indexOwners[$idxName], 'second' => $set->id(), 'migration' => $name],
                );
            }
            $indexOwners[$idxName] = $set->id();
            $physicalIndexes[] = [
                'name' => $idxName,
                'table' => $tbl,
                'owner' => $set->package,
            ];
        }

        return $physicalIndexes;
    }

    private function resolvePhysicalTableName(string $logical, ?string $extendsClass, bool $hasTablesFalse): string
    {
        if ($extendsClass !== null) {
            try {
                $container = Container::getInstance();
                $tags = [VendorMigrationResolver::class];
                $legacyTags = $this->config->get('corex-schema.legacy_resolver_tags', []);
                if (is_array($legacyTags)) {
                    foreach ($legacyTags as $legacyTag) {
                        if (is_string($legacyTag) && $legacyTag !== '' && ! in_array($legacyTag, $tags, true)) {
                            $tags[] = $legacyTag;
                        }
                    }
                }
                foreach ($tags as $tag) {
                    foreach ($container->tagged($tag) as $resolver) {
                        if ($resolver instanceof VendorMigrationResolver && $resolver->supports($extendsClass)) {
                            return $resolver->resolveTableName($logical, $this->config, $hasTablesFalse);
                        }
                    }
                }
            } catch (\Throwable) {
                // Fall through to core vendor resolvers when container tag is unavailable.
            }
        }
        if ($extendsClass === 'VaulterMigration') {
            $prefix = (string) $this->config->get('vaulter.database.table_prefix', 'v_');

            return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
        }
        if ($extendsClass === 'PackmanMigration' && ! $hasTablesFalse) {
            $prefix = (string) $this->config->get('packman.schema.table_prefix', 'pmn_');

            return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
        }

        return $logical;
    }

    /** @param array<string, string> $prefixOwners prefix => owner package */
    private function assertPhysicalTableAllowed(string $table, SchemaSet $set, string $migration, array $prefixOwners): void
    {
        if (strlen($table) > ConstraintNames::MAX_IDENTIFIER) {
            throw new SchemaPlanException(
                'identifier_too_long',
                "Physical table '{$table}' in '{$migration}' exceeds PostgreSQL 63-byte identifier limit.",
                ['table' => $table, 'length' => strlen($table)],
            );
        }

        $underscorePos = strpos($table, '_');
        if ($underscorePos !== false && $underscorePos >= 2 && $underscorePos <= 3) {
            $tablePrefix = substr($table, 0, $underscorePos);
            if (isset($prefixOwners[$tablePrefix]) && $prefixOwners[$tablePrefix] !== $set->package) {
                throw new SchemaPlanException(
                    'foreign_prefix',
                    "Migration '{$migration}' owned by '{$set->package}' touches table '{$table}' with foreign prefix '{$tablePrefix}_' owned by '{$prefixOwners[$tablePrefix]}'.",
                    [
                        'migration' => $migration,
                        'table' => $table,
                        'owner' => $set->package,
                        'prefixOwner' => $prefixOwners[$tablePrefix],
                    ],
                );
            }
        }

        if (isset($this->policy->packageTablePrefixes[$set->package])) {
            $allowedPrefixes = $this->policy->packageTablePrefixes[$set->package];
            $matched = false;
            foreach ($allowedPrefixes as $allowedPrefix) {
                if (str_starts_with($table, $allowedPrefix)) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                throw new SchemaPlanException(
                    'foreign_prefix',
                    "Migration '{$migration}' owned by '{$set->package}' touches table '{$table}' outside its allowed prefixes [".implode(', ', $allowedPrefixes).'].',
                    ['migration' => $migration, 'table' => $table, 'owner' => $set->package, 'allowed' => $allowedPrefixes],
                );
            }
        }
    }
}
