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

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'connection' => $this->connection,
            'database' => $this->database,
            'schema' => $this->schema,
            'session' => $this->session,
            'relations' => $this->relations,
            'columns' => $this->columns,
            'constraints' => $this->constraints,
            'indexes' => $this->indexes,
            'triggers' => $this->triggers,
            'functions' => $this->functions,
            'hasJournalTable' => $this->hasJournalTable,
            'journal' => $this->journal,
            'journalDuplicates' => $this->journalDuplicates,
            'hasModuleRecordsTable' => $this->hasModuleRecordsTable,
            'moduleRecords' => $this->moduleRecords,
            'catalogDigest' => $this->catalogDigest,
        ];
    }

    /** The external reference binds the payload even when it omits catalogDigest. */
    public static function pinned(array $data, mixed $pin, string $connection = '', string $database = '', string $schema = 'public'): self
    {
        if (!is_string($pin) || $pin === '' || (isset($data['catalogDigest']) && $data['catalogDigest'] !== $pin)) {
            throw new Exceptions\SchemaPlanException('catalog_baseline_corrupt', 'Missing or inconsistent catalog pin.');
        }
        foreach (['relations', 'columns', 'constraints', 'indexes', 'triggers', 'functions', 'moduleRecords'] as $section) {
            if (!is_array($data[$section] ?? null)) {
                throw new Exceptions\SchemaPlanException('catalog_baseline_corrupt', "Missing catalog section '{$section}'.");
            }
        }
        $data['catalogDigest'] = $pin;

        return self::fromNormalizedArray($data, $connection, $database, $schema);
    }

    public static function core(array $map, string $profile, string $connection = '', string $database = ''): self
    {
        $app = $map['profiles'][$profile]['connections']['app'] ?? [];
        $pin = $app['coreBaseline'] ?? $app['expectedCatalog'] ?? null;
        if (!is_string($pin) || !is_array($map['catalogBaselines'][$pin] ?? null)) {
            throw new Exceptions\SchemaPlanException('catalog_baseline_missing', "Missing core baseline for '{$profile}'.");
        }

        return self::pinned($map['catalogBaselines'][$pin], $pin, $connection, $database);
    }

    /** @param array<string, self> $deltas Verified package => snapshot. */
    public function compose(array $deltas): self
    {
        $merged = $this->normalizedStructure();
        $names = array_fill_keys(array_keys($this->relations), true);
        foreach ($this->indexes as $indexes) {
            $names += array_fill_keys(array_keys($indexes), true);
        }
        $claims = [];
        foreach ($this->moduleRecords as $record) {
            $claims[$record['record_type']][$record['reference']] = true;
        }
        foreach ($deltas as $owner => $delta) {
            $objects = ['table' => $delta->relations];
            foreach ($delta->columns as $table => $columns) {
                foreach ($columns as $column) {
                    $objects['column'][$table.'.'.$column['attname']] = true;
                }
            }
            foreach ($delta->relations as $name => $_) {
                if (isset($names[$name])) {
                    throw new Exceptions\SchemaPlanException('duplicate_table', "Duplicate relation '{$name}'.");
                }
                $names[$name] = true;
            }
            foreach ($delta->indexes as $indexes) {
                foreach ($indexes as $index => $_) {
                    if (isset($names[$index])) {
                        throw new Exceptions\SchemaPlanException('duplicate_index', "Duplicate relation '{$index}'.");
                    }
                    $names[$index] = $objects['index'][$index] = true;
                }
            }
            foreach ($delta->moduleRecords as $record) {
                $type = $record['record_type'];
                $ref = $record['reference'];
                if (isset($claims[$type][$ref]) || $record['module_name'] !== $owner || !isset($objects[$type][$ref])) {
                    throw new Exceptions\SchemaPlanException('owner_mismatch', "Invalid or duplicate claim '{$type}:{$ref}' by '{$owner}'.");
                }
                $claims[$type][$ref] = true;
                $merged['moduleRecords'][] = $record;
            }
            foreach ($delta->schemaTables() as $table) {
                if (!isset($claims['table'][$table])) {
                    throw new Exceptions\SchemaPlanException('owner_mismatch', "Missing claim for '{$table}'.");
                }
            }
            foreach (['relations', 'columns', 'constraints', 'indexes', 'triggers', 'functions'] as $section) {
                foreach ($delta->{$section} as $name => $value) {
                    if (isset($merged[$section][$name])) {
                        throw new Exceptions\SchemaPlanException('catalog_conflict', "Duplicate {$section} entry '{$name}'.");
                    }
                    if ($section !== 'functions' && !isset($delta->relations[$name])) {
                        throw new Exceptions\SchemaPlanException('owner_mismatch', "Foreign {$section} target '{$name}'.");
                    }
                    $merged[$section][$name] = $value;
                }
            }
        }

        return self::fromNormalizedArray($merged, $this->connection, $this->database, $this->schema);
    }

    /**
     * Reconstructs a verified normalized catalog baseline from schema-map.json or saved evidence.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromNormalizedArray(
        array $data,
        string $connection = '',
        string $database = '',
        string $schema = 'public',
    ): self {
        $relations = is_array($data['relations'] ?? null) ? $data['relations'] : [];
        $columns = is_array($data['columns'] ?? null) ? $data['columns'] : [];
        $constraints = is_array($data['constraints'] ?? null) ? $data['constraints'] : [];
        $indexes = is_array($data['indexes'] ?? null) ? $data['indexes'] : [];
        $triggers = is_array($data['triggers'] ?? null) ? $data['triggers'] : [];
        $functions = is_array($data['functions'] ?? null) ? $data['functions'] : [];
        $moduleRecords = is_array($data['moduleRecords'] ?? null) ? $data['moduleRecords'] : [];
        $journal = is_array($data['journal'] ?? null) ? $data['journal'] : [];

        ksort($relations, SORT_STRING);
        ksort($columns, SORT_STRING);
        ksort($constraints, SORT_STRING);
        ksort($indexes, SORT_STRING);
        ksort($triggers, SORT_STRING);
        ksort($functions, SORT_STRING);
        usort($moduleRecords, static fn (array $a, array $b): int =>
            strcmp($a['record_type'], $b['record_type'])
            ?: strcmp($a['reference'], $b['reference'])
            ?: strcmp($a['module_name'], $b['module_name']));

        $normalized = [
            'relations' => $relations,
            'columns' => $columns,
            'constraints' => $constraints,
            'indexes' => $indexes,
            'triggers' => $triggers,
            'functions' => $functions,
            'moduleRecords' => $moduleRecords,
        ];
        $computedDigest = self::computeDigest($normalized);
        $declaredDigest = is_string($data['catalogDigest'] ?? null) ? $data['catalogDigest'] : null;
        if ($declaredDigest !== null && ! hash_equals($declaredDigest, $computedDigest)) {
            throw new Exceptions\SchemaPlanException(
                'catalog_baseline_corrupt',
                "Catalog baseline digest mismatch: declared '{$declaredDigest}', computed '{$computedDigest}'.",
                ['declared' => $declaredDigest, 'computed' => $computedDigest],
            );
        }

        return new self(
            connection: $connection,
            database: $database,
            schema: $schema,
            session: is_array($data['session'] ?? null) ? $data['session'] : [],
            relations: $relations,
            columns: $columns,
            constraints: $constraints,
            indexes: $indexes,
            triggers: $triggers,
            functions: $functions,
            hasJournalTable: isset($relations['migrations']),
            journal: $journal,
            journalDuplicates: [],
            hasModuleRecordsTable: isset($relations['mod_records']),
            moduleRecords: $moduleRecords,
            catalogDigest: $computedDigest,
        );
    }
}
