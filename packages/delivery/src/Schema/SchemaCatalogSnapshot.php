<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

/**
 * Normalized, OID-free PostgreSQL 17 catalog + migration journal + module ownership snapshot.
 */
final readonly class SchemaCatalogSnapshot
{
    /**
     * @param  array<string, mixed>  $session
     * @param  array<string, array<string, mixed>>  $relations  tableName => metadata (excluding OID)
     * @param  array<string, list<array<string, mixed>>>  $columns  tableName => ordered list of columns by attnum
     * @param  array<string, array<string, array<string, mixed>>>  $constraints  tableName => conname => def
     * @param  array<string, array<string, array<string, mixed>>>  $indexes  tableName => indexName => def
     * @param  array<string, array<string, array<string, mixed>>>  $triggers  tableName => tgname => def
     * @param  array<string, array<string, mixed>>  $functions  "proname(args)" => metadata with bodySha256 only
     * @param  list<array{migration: string, batch: int}>  $journal  ordered migration journal entries
     * @param  list<string>  $journalDuplicates  migration names with count(*) <> 1
     * @param  list<array{module_name: string, record_type: string, reference: string}>  $moduleRecords
     */
    public function __construct(
        public string $connection,
        public string $database,
        public string $schema,
        public array $session,
        public array $relations,
        public array $columns,
        public array $constraints,
        public array $indexes,
        public array $triggers,
        public array $functions,
        public bool $hasJournalTable,
        public array $journal,
        public array $journalDuplicates,
        public bool $hasModuleRecordsTable,
        public array $moduleRecords,
        public string $catalogDigest,
    ) {}

    /** @return list<string> */
    public function appliedMigrationNames(): array
    {
        return array_values(array_map(static fn (array $row): string => $row['migration'], $this->journal));
    }

    /** @return list<string> User/application tables excluding Laravel's migrations table. */
    public function schemaTables(): array
    {
        $tables = [];
        foreach ($this->relations as $name => $meta) {
            if (($meta['relkind'] ?? '') === 'r' || ($meta['relkind'] ?? '') === 'p') {
                if ($name !== 'migrations') {
                    $tables[] = $name;
                }
            }
        }
        sort($tables, SORT_STRING);

        return $tables;
    }

    /** @return array<string, mixed> Normalized catalog payload used for digest calculation (excludes session PID/timestamps/batches). */
    public function normalizedStructure(): array
    {
        return [
            'relations' => $this->relations,
            'columns' => $this->columns,
            'constraints' => $this->constraints,
            'indexes' => $this->indexes,
            'triggers' => $this->triggers,
            'functions' => $this->functions,
            'moduleRecords' => $this->moduleRecords,
        ];
    }

    public static function computeDigest(array $normalizedStructure): string
    {
        return hash('sha256', json_encode($normalizedStructure, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
