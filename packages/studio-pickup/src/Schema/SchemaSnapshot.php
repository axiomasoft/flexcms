<?php

declare(strict_types=1);

namespace Studio\Pickup\Schema;

use Studio\Pickup\Exceptions\SchemaCompileException;

/**
 * Canonical normalized representation of `schema.lock.json`.
 * Object keys are recursively sorted so key permutation never alters the digest,
 * while ordered list elements preserve their positional order.
 */
final readonly class SchemaSnapshot
{
    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  list<string>  $tables
     * @param  list<array<string, mixed>>  $indexes
     * @param  list<array<string, mixed>>  $constraints
     * @param  list<string>  $exposedFields
     * @param  list<array<string, mixed>>  $views
     */
    public function __construct(
        public string $generatorVersion,
        public string $typeKey,
        public string $package,
        public string $tablePrefix,
        public string $primaryTable,
        public int $schemaVersion,
        public array $fields,
        public array $tables,
        public array $indexes,
        public array $constraints,
        public array $exposedFields,
        public array $views,
        public string $digest,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['generatorVersion', 'typeKey', 'package', 'tablePrefix', 'primaryTable', 'schemaVersion', 'fields', 'tables', 'indexes', 'constraints', 'exposedFields', 'views'] as $required) {
            if (! array_key_exists($required, $data)) {
                throw new SchemaCompileException(
                    'invalid_schema_lock',
                    "schema.lock.json is missing required key '{$required}'.",
                    ['missingKey' => $required],
                );
            }
        }

        $body = self::normalizeAssociativeKeys([
            'generatorVersion' => (string) $data['generatorVersion'],
            'typeKey' => (string) $data['typeKey'],
            'package' => (string) $data['package'],
            'tablePrefix' => (string) $data['tablePrefix'],
            'primaryTable' => (string) $data['primaryTable'],
            'schemaVersion' => (int) $data['schemaVersion'],
            'fields' => array_values($data['fields']),
            'tables' => array_values($data['tables']),
            'indexes' => array_values($data['indexes']),
            'constraints' => array_values($data['constraints']),
            'exposedFields' => array_values($data['exposedFields']),
            'views' => array_values($data['views']),
        ]);

        $computed = self::computeDigest($body);
        if (isset($data['digest']) && is_string($data['digest']) && ! hash_equals($computed, $data['digest'])) {
            throw new SchemaCompileException(
                'schema_lock_digest_mismatch',
                "schema.lock.json digest mismatch: declared '{$data['digest']}', computed '{$computed}'.",
                ['declared' => $data['digest'], 'computed' => $computed],
            );
        }

        return new self(
            generatorVersion: $body['generatorVersion'],
            typeKey: $body['typeKey'],
            package: $body['package'],
            tablePrefix: $body['tablePrefix'],
            primaryTable: $body['primaryTable'],
            schemaVersion: $body['schemaVersion'],
            fields: $body['fields'],
            tables: $body['tables'],
            indexes: $body['indexes'],
            constraints: $body['constraints'],
            exposedFields: $body['exposedFields'],
            views: $body['views'],
            digest: $computed,
        );
    }

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new SchemaCompileException('missing_schema_lock', "Schema lock file not found: {$path}", ['path' => $path]);
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new SchemaCompileException('unreadable_schema_lock', "Unable to read schema lock file: {$path}", ['path' => $path]);
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SchemaCompileException('invalid_schema_lock', "Malformed JSON in {$path}", ['path' => $path], $e);
        }
        if (! is_array($decoded)) {
            throw new SchemaCompileException('invalid_schema_lock', "Schema lock root must be an object in {$path}", ['path' => $path]);
        }

        return self::fromArray($decoded);
    }

    /**
     * Recursively sorts keys of associative arrays while keeping list arrays in exact positional order.
     */
    public static function normalizeAssociativeKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalizeAssociativeKeys($item), $value);
        }
        ksort($value, SORT_STRING);
        $normalized = [];
        foreach ($value as $k => $v) {
            $normalized[$k] = self::normalizeAssociativeKeys($v);
        }

        return $normalized;
    }

    /** @param array<string, mixed> $body */
    public static function computeDigest(array $body): string
    {
        $normalized = self::normalizeAssociativeKeys($body);

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return self::normalizeAssociativeKeys([
            'constraints' => $this->constraints,
            'digest' => $this->digest,
            'exposedFields' => $this->exposedFields,
            'fields' => $this->fields,
            'generatorVersion' => $this->generatorVersion,
            'indexes' => $this->indexes,
            'package' => $this->package,
            'primaryTable' => $this->primaryTable,
            'schemaVersion' => $this->schemaVersion,
            'tablePrefix' => $this->tablePrefix,
            'tables' => $this->tables,
            'typeKey' => $this->typeKey,
            'views' => $this->views,
        ]);
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
