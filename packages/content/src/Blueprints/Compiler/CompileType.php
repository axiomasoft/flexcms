<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Compiler;

use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\FieldNamePolicy;
use FlexCMS\Content\Blueprints\TypeDefinition;

/**
 * Off-web Blueprint schema compiler.
 * Compiles any code-first TypeDefinition against its previous SchemaSnapshot (schema.lock.json)
 * into a deterministic ChangePlan: normalized lock, diff, additive PackmanMigration,
 * generated typed fields helper, form rules, public projection allowlist, and affected views report.
 *
 * Strictly forbids execution inside a web/HTTP process (`web_ddl_forbidden`).
 */
final readonly class CompileType
{
    public const string GENERATOR_VERSION = '2.0.0';

    /**
     * @param  list<string>  $defaultReadableFields
     */
    public function __construct(
        private FieldNamePolicy $namePolicy = new FieldNamePolicy,
        private string $generatedNamespace = 'FlexCMS\\Content\\Blueprints\\Generated',
        private ?string $generatedClassName = null,
        private array $defaultReadableFields = ['id'],
    ) {}

    /**
     * @param  array<string, string>  $existingPrefixOwners  ownerPackage => tablePrefix
     * @param  list<string>  $extraSqlStatements
     */
    public function handle(
        TypeDefinition $type,
        ?SchemaSnapshot $previous = null,
        string $generatorVersion = self::GENERATOR_VERSION,
        ?string $selectedPrefix = null,
        array $existingPrefixOwners = [],
        bool $inWebContext = false,
        array $extraSqlStatements = [],
    ): ChangePlan {
        $this->assertOffWebProcess($inWebContext);
        $prefix = $selectedPrefix ?? $type->tablePrefix;
        $this->validatePrefixAndIdentifiers($type, $prefix, $existingPrefixOwners);

        $seenIds = [];
        $seenColumns = [];
        $normalizedFields = [];
        $exposedFields = [];

        foreach ($type->fields as $field) {
            $field->assertNamePolicy($this->namePolicy);

            if (isset($seenIds[$field->id])) {
                throw new SchemaCompileException(
                    'duplicate_field_id',
                    "Duplicate stable field ID '{$field->id}' in type '{$type->typeKey}'.",
                    ['fieldId' => $field->id],
                );
            }
            $seenIds[$field->id] = $field;

            if ($field->implicitExpose) {
                throw new SchemaCompileException(
                    'implicit_public_exposure',
                    "Field '{$field->id}' attempted implicit JSON/public exposure; explicit exposeAs() is required.",
                    ['fieldId' => $field->id],
                );
            }

            if ($field->kind !== 'ordered_list') {
                foreach ($field->columns as $col) {
                    if (isset($seenColumns[$col])) {
                        throw new SchemaCompileException(
                            'duplicate_column',
                            "Duplicate storage column '{$col}' claimed by '{$seenColumns[$col]}' and '{$field->id}'.",
                            ['column' => $col, 'first' => $seenColumns[$col], 'second' => $field->id],
                        );
                    }
                    $seenColumns[$col] = $field->id;
                }
            }

            if ($field->checkExpression !== null && stripos($field->checkExpression, 'concurrently') !== false) {
                throw new SchemaCompileException(
                    'concurrent_index_forbidden',
                    "Field '{$field->id}' check expression must not contain CONCURRENTLY.",
                    ['fieldId' => $field->id],
                );
            }

            if ($field->exposeAs !== null) {
                $exposedFields[] = $field->exposeAs;
            }

            $normalizedFields[] = SchemaSnapshot::normalizeAssociativeKeys($field->toArray());
        }

        $tables = $type->tables;
        $constraints = $type->constraints;
        $seenConstraintNames = [];
        foreach ($constraints as $c) {
            $seenConstraintNames[$c['table'].'.'.$c['name']] = true;
        }
        foreach ($type->fields as $field) {
            if ($field->checkName !== null && $field->checkExpression !== null) {
                $table = $field->childTable ?? $type->primaryTable;
                $fullName = $table.'_'.$field->checkName.'_ck';
                if (strlen($fullName) > 63) {
                    throw new SchemaCompileException(
                        'identifier_too_long',
                        "Constraint name '{$fullName}' exceeds PostgreSQL 63-byte limit.",
                        ['constraint' => $fullName],
                    );
                }
                if (! isset($seenConstraintNames[$table.'.'.$fullName])) {
                    $constraints[] = [
                        'table' => $table,
                        'name' => $fullName,
                        'kind' => 'check',
                        'expression' => $field->checkExpression,
                    ];
                    $seenConstraintNames[$table.'.'.$fullName] = true;
                }
            }
        }

        $lock = SchemaSnapshot::fromArray([
            'generatorVersion' => $generatorVersion,
            'typeKey' => $type->typeKey,
            'package' => $type->package,
            'tablePrefix' => $type->tablePrefix,
            'primaryTable' => $type->primaryTable,
            'schemaVersion' => $type->schemaVersion,
            'fields' => $normalizedFields,
            'tables' => $tables,
            'indexes' => $type->indexes,
            'constraints' => $constraints,
            'exposedFields' => $exposedFields,
            'views' => $type->views,
        ]);

        $diff = [];
        $sqlStatements = [];
        $addedFields = [];

        if ($previous instanceof SchemaSnapshot) {
            if ($previous->typeKey !== $type->typeKey) {
                throw new SchemaCompileException(
                    'type_key_mismatch',
                    "Previous schema.lock belongs to '{$previous->typeKey}', cannot compile '{$type->typeKey}'.",
                    ['previous' => $previous->typeKey, 'current' => $type->typeKey],
                );
            }
            if ($type->schemaVersion < $previous->schemaVersion) {
                throw new SchemaCompileException(
                    'schema_version_regression',
                    "Target schemaVersion {$type->schemaVersion} cannot be lower than previous {$previous->schemaVersion}.",
                    ['previous' => $previous->schemaVersion, 'current' => $type->schemaVersion],
                );
            }

            $prevById = [];
            foreach ($previous->fields as $pf) {
                $prevById[(string) $pf['id']] = $pf;
            }

            foreach ($prevById as $prevId => $pf) {
                if (! isset($seenIds[$prevId])) {
                    throw new SchemaCompileException(
                        'destructive_field_drop',
                        "Cannot drop existing field '{$prevId}' during compatible transition.",
                        ['fieldId' => $prevId],
                    );
                }
            }

            foreach ($type->fields as $field) {
                if (isset($prevById[$field->id])) {
                    $this->diffExistingField($field, $prevById[$field->id], $diff);
                } else {
                    $this->validateAddedField($field, $type->primaryTable);
                    $addedFields[] = $field;
                    $diff[] = [
                        'op' => 'add_field',
                        'fieldId' => $field->id,
                        'table' => $type->primaryTable,
                        'column' => $field->column,
                        'storageType' => $this->formatPgType($field),
                        'nullable' => true,
                        'requiredOnCreate' => $field->requiredOnCreate,
                        'exposeAs' => $field->exposeAs,
                        'checkName' => $field->checkName,
                        'checkExpression' => $field->checkExpression,
                    ];

                    $sqlStatements[] = sprintf(
                        'ALTER TABLE %s ADD COLUMN %s %s;',
                        $type->primaryTable,
                        $field->column,
                        $this->formatPgType($field),
                    );
                    if ($field->checkName !== null && $field->checkExpression !== null) {
                        $sqlStatements[] = sprintf(
                            'ALTER TABLE %s ADD CONSTRAINT %s_%s_ck CHECK (%s);',
                            $type->primaryTable,
                            $type->primaryTable,
                            $field->checkName,
                            $field->checkExpression,
                        );
                    }
                }
            }
        }

        foreach ($extraSqlStatements as $stmt) {
            $sqlStatements[] = $stmt;
        }

        $migrationFilename = null;
        $migrationPhp = null;
        if ($addedFields !== []) {
            $migrationFilename = $this->resolveMigrationFilename($prefix, $addedFields);
            $migrationPhp = $this->renderAdditiveMigration($type->primaryTable, $addedFields);
        }

        $formRules = $this->buildFormRules($type);
        $readableFields = $this->buildReadableFields($type, $previous);
        $affectedViews = $this->buildAffectedViews($type, $diff);
        $generatedFieldsPhp = $this->renderGeneratedFields($type, $lock, $formRules, $readableFields, $affectedViews);

        $planCanonical = SchemaSnapshot::normalizeAssociativeKeys([
            'affectedViews' => $affectedViews,
            'diff' => $diff,
            'formRules' => $formRules,
            'generatorVersion' => $generatorVersion,
            'lockDigest' => $lock->digest,
            'migrationFilename' => $migrationFilename,
            'migrationPhpSha256' => $migrationPhp !== null ? hash('sha256', $migrationPhp) : null,
            'previousDigest' => $previous?->digest,
            'readableFields' => $readableFields,
            'sqlStatements' => $sqlStatements,
        ]);
        $planDigest = hash('sha256', json_encode($planCanonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return new ChangePlan(
            lock: $lock,
            lockJson: $lock->toJson(),
            previousDigest: $previous?->digest,
            diff: $diff,
            migrationFilename: $migrationFilename,
            migrationPhp: $migrationPhp,
            sqlStatements: $sqlStatements,
            generatedFieldsPhp: $generatedFieldsPhp,
            formRules: $formRules,
            readableFields: $readableFields,
            affectedViews: $affectedViews,
            planDigest: $planDigest,
        );
    }

    /**
     * Generates a clean Layer-1 physical table DDL template (`ct_{handle}`) for Blueprints.
     */
    public function renderCreateTableSql(TypeDefinition $type): string
    {
        $table = $type->primaryTable;

        return sprintf(
            "CREATE TABLE %s (\n"
            ."    installation_id uuid NOT NULL,\n"
            ."    site_id         uuid NOT NULL,\n"
            ."    id              uuid NOT NULL,\n"
            ."    locale          varchar(16) COLLATE \"C\" NOT NULL,\n"
            ."    slug            varchar(191) COLLATE \"C\" NOT NULL,\n"
            ."    title           varchar(255) NOT NULL,\n"
            ."    custom_attrs    jsonb NOT NULL DEFAULT '{}'::jsonb,\n"
            ."    version         bigint NOT NULL DEFAULT 1,\n"
            ."    updated_at      timestamptz(6) NOT NULL,\n"
            ."    CONSTRAINT %s_pk PRIMARY KEY (installation_id, site_id, id, locale),\n"
            ."    CONSTRAINT %s_slug_uq UNIQUE (installation_id, site_id, locale, slug)\n"
            .");\n"
            .'CREATE INDEX %s_attrs_gin ON %s USING gin (custom_attrs jsonb_path_ops);',
            $table,
            $table,
            $table,
            $table,
            $table,
        );
    }

    private function assertOffWebProcess(bool $inWebContext): void
    {
        if ($inWebContext || ! in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            throw new SchemaCompileException(
                'web_ddl_forbidden',
                'Schema compilation and DDL generation are strictly forbidden inside a web/HTTP process.',
                ['sapi' => PHP_SAPI, 'inWebContext' => $inWebContext],
            );
        }
    }

    /**
     * @param  array<string, string>  $existingPrefixOwners
     */
    private function validatePrefixAndIdentifiers(
        TypeDefinition $type,
        string $selectedPrefix,
        array $existingPrefixOwners,
    ): void {
        foreach ([$type->tablePrefix, $selectedPrefix] as $prefix) {
            if (strlen($prefix) < 2 || strlen($prefix) > 3 || ! ctype_lower($prefix)) {
                throw new SchemaCompileException(
                    'invalid_prefix',
                    "Table prefix '{$prefix}' must be 2 or 3 lowercase ASCII letters.",
                    ['prefix' => $prefix],
                );
            }
        }
        if ($type->tablePrefix !== $selectedPrefix) {
            throw new SchemaCompileException(
                'prefix_mismatch',
                "TypeDefinition prefix '{$type->tablePrefix}' does not match selected prefix '{$selectedPrefix}'.",
                ['typePrefix' => $type->tablePrefix, 'selectedPrefix' => $selectedPrefix],
            );
        }

        $ownersByPrefix = [];
        foreach ($existingPrefixOwners as $pkg => $pref) {
            if (isset($ownersByPrefix[$pref]) && $ownersByPrefix[$pref] !== $pkg) {
                throw new SchemaCompileException(
                    'prefix_conflict',
                    "Table prefix '{$pref}' is claimed by both '{$ownersByPrefix[$pref]}' and '{$pkg}'.",
                    ['prefix' => $pref, 'first' => $ownersByPrefix[$pref], 'second' => $pkg],
                );
            }
            $ownersByPrefix[$pref] = $pkg;
        }
        if (isset($ownersByPrefix[$selectedPrefix]) && $ownersByPrefix[$selectedPrefix] !== $type->package) {
            throw new SchemaCompileException(
                'prefix_conflict',
                "Table prefix '{$selectedPrefix}' is already owned by '{$ownersByPrefix[$selectedPrefix]}', cannot assign to '{$type->package}'.",
                ['prefix' => $selectedPrefix, 'first' => $ownersByPrefix[$selectedPrefix], 'second' => $type->package],
            );
        }

        $expectedTablePrefix = $selectedPrefix.'_';
        foreach ($type->tables as $table) {
            if (! str_starts_with($table, $expectedTablePrefix)) {
                throw new SchemaCompileException(
                    'foreign_table_prefix',
                    "Table '{$table}' must start with prefix '{$expectedTablePrefix}'.",
                    ['table' => $table, 'expectedPrefix' => $expectedTablePrefix],
                );
            }
            if (strlen($table) > 63) {
                throw new SchemaCompileException(
                    'identifier_too_long',
                    "Table name '{$table}' exceeds PostgreSQL 63-byte identifier limit.",
                    ['table' => $table],
                );
            }
        }
        foreach ($type->indexes as $idx) {
            $name = $idx['name'];
            if (strlen($name) > 63) {
                throw new SchemaCompileException(
                    'identifier_too_long',
                    "Index name '{$name}' exceeds PostgreSQL 63-byte identifier limit.",
                    ['index' => $name],
                );
            }
            if (stripos($name, 'concurrently') !== false) {
                throw new SchemaCompileException(
                    'concurrent_index_forbidden',
                    "Index '{$name}' must not use CONCURRENTLY inside transactional module set.",
                    ['index' => $name],
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $pf
     * @param  list<array<string, mixed>>  $diff
     */
    private function diffExistingField(Field $field, array $pf, array &$diff): void
    {
        if (($pf['column'] ?? null) !== $field->column || ($pf['columns'] ?? []) !== $field->columns) {
            throw new SchemaCompileException(
                'column_rename_forbidden',
                "Field '{$field->id}' cannot rename storage columns in place.",
                ['fieldId' => $field->id, 'previous' => $pf['columns'] ?? [], 'current' => $field->columns],
            );
        }

        if (($pf['kind'] ?? null) !== $field->kind || ($pf['storageType'] ?? null) !== $field->storageType) {
            throw new SchemaCompileException(
                'lossy_type_change',
                "Field '{$field->id}' cannot change storage type from '{$pf['storageType']}' to '{$field->storageType}' in place; add a separate column with explicit conversion.",
                ['fieldId' => $field->id, 'previousType' => $pf['storageType'], 'currentType' => $field->storageType],
            );
        }

        $prevMax = isset($pf['max']) ? (int) $pf['max'] : null;
        if ($prevMax !== null && $field->max !== null && $field->max < $prevMax) {
            throw new SchemaCompileException(
                'lossy_type_change',
                "Field '{$field->id}' cannot narrow max length from {$prevMax} to {$field->max} in place.",
                ['fieldId' => $field->id, 'previousMax' => $prevMax, 'currentMax' => $field->max],
            );
        }

        $prevNullable = (bool) ($pf['nullable'] ?? true);
        if ($prevNullable && ! $field->nullable) {
            throw new SchemaCompileException(
                'tightening_requires_separate_release',
                "Field '{$field->id}' cannot tighten nullable column to NOT NULL during the transition release.",
                ['fieldId' => $field->id],
            );
        }

        if (($pf['label'] ?? '') !== $field->label) {
            $diff[] = [
                'op' => 'rename_label_only',
                'fieldId' => $field->id,
                'from' => (string) ($pf['label'] ?? ''),
                'to' => $field->label,
            ];
        }

        if (($pf['exposeAs'] ?? null) !== $field->exposeAs) {
            $diff[] = [
                'op' => 'exposure_change',
                'fieldId' => $field->id,
                'from' => $pf['exposeAs'] ?? null,
                'to' => $field->exposeAs,
            ];
        }
    }

    private function validateAddedField(Field $field, string $primaryTable): void
    {
        if (! $field->nullable || ! $field->nullableDuringTransition) {
            throw new SchemaCompileException(
                'non_nullable_expansion_forbidden',
                "New field '{$field->id}' on existing table '{$primaryTable}' must be nullableDuringTransition() in expansion phase.",
                ['fieldId' => $field->id, 'table' => $primaryTable],
            );
        }
        if ($field->column === null) {
            throw new SchemaCompileException(
                'unsupported_additive_field',
                "Additive field '{$field->id}' must map to a physical column on '{$primaryTable}'.",
                ['fieldId' => $field->id],
            );
        }
    }

    private function formatPgType(Field $field): string
    {
        if ($field->storageType === 'varchar' && $field->max !== null) {
            return "varchar({$field->max})";
        }
        if ($field->storageType === 'numeric') {
            $precision = is_int($field->meta['precision'] ?? null) ? $field->meta['precision'] : 12;
            $scale = is_int($field->meta['scale'] ?? null) ? $field->meta['scale'] : 2;

            return "numeric({$precision},{$scale})";
        }

        return $field->storageType ?? 'text';
    }

    /** @param list<Field> $addedFields */
    private function resolveMigrationFilename(string $prefix, array $addedFields): string
    {
        $cols = array_map(static fn (Field $f): string => (string) $f->column, $addedFields);

        return "2026_12_30_810020_add_{$prefix}_".implode('_', $cols).'.php';
    }

    /** @param list<Field> $addedFields */
    private function renderAdditiveMigration(string $primaryTable, array $addedFields): string
    {
        $blueprintLines = [];
        $checkLines = [];

        foreach ($addedFields as $field) {
            $col = (string) $field->column;
            if ($field->storageType === 'varchar' && $field->max !== null) {
                $blueprintLines[] = "            \$table->string('{$col}', {$field->max})->nullable();";
            } elseif ($field->storageType === 'integer') {
                $blueprintLines[] = "            \$table->integer('{$col}')->nullable();";
            } elseif ($field->storageType === 'numeric') {
                $precision = is_int($field->meta['precision'] ?? null) ? $field->meta['precision'] : 12;
                $scale = is_int($field->meta['scale'] ?? null) ? $field->meta['scale'] : 2;
                $blueprintLines[] = "            \$table->decimal('{$col}', {$precision}, {$scale})->nullable();";
            } elseif ($field->storageType === 'boolean') {
                $blueprintLines[] = "            \$table->boolean('{$col}')->nullable();";
            } elseif ($field->storageType === 'timestamptz') {
                $blueprintLines[] = "            \$table->timestampTz('{$col}')->nullable();";
            } elseif ($field->storageType === 'uuid') {
                $blueprintLines[] = "            \$table->uuid('{$col}')->nullable();";
            } elseif ($field->storageType === 'jsonb') {
                $blueprintLines[] = "            \$table->jsonb('{$col}')->nullable();";
            } else {
                $blueprintLines[] = "            \$table->text('{$col}')->nullable();";
            }

            if ($field->checkName !== null && $field->checkExpression !== null) {
                $escapedExpr = str_replace('"', '\\"', $field->checkExpression);
                $checkLines[] = "        \$this->check('{$primaryTable}', '{$field->checkName}', \"{$escapedExpr}\");";
            }
        }

        $bpBody = implode("\n", $blueprintLines);
        $checksBody = $checkLines !== [] ? "\n".implode("\n", $checkLines) : '';

        return <<<PHP
<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        \$this->schema()->table('{$primaryTable}', function (Blueprint \$table): void {
{$bpBody}
        });{$checksBody}
    }
};

PHP;
    }

    /** @return array<int, array<string, list<string>>> */
    private function buildFormRules(TypeDefinition $type): array
    {
        $versions = [];
        for ($v = 1; $v <= $type->schemaVersion; $v++) {
            $rules = [];
            foreach ($type->fields as $field) {
                if ($field->sinceVersion > $v) {
                    continue;
                }
                $key = $field->exposeAs ?? $field->column ?? $field->id;
                /** @var list<string> $fieldRules */
                $fieldRules = [];
                $fieldRules[] = $field->requiredOnCreate ? 'required' : 'nullable';
                if (in_array($field->kind, ['text', 'reference', 'slug', 'rich_text'], true)) {
                    $fieldRules[] = 'string';
                    if ($field->max !== null) {
                        $fieldRules[] = 'max:'.$field->max;
                    }
                    if ($field->kind === 'slug') {
                        $fieldRules[] = 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
                    }
                } elseif ($field->kind === 'integer') {
                    $fieldRules[] = 'integer';
                    if ($field->rangeMin !== null) {
                        $fieldRules[] = 'min:'.$field->rangeMin;
                    }
                    if ($field->rangeMax !== null) {
                        $fieldRules[] = 'max:'.$field->rangeMax;
                    }
                } elseif ($field->kind === 'decimal') {
                    $fieldRules[] = 'numeric';
                } elseif ($field->kind === 'boolean') {
                    $fieldRules[] = 'boolean';
                } elseif ($field->kind === 'datetime') {
                    $fieldRules[] = 'date';
                } elseif ($field->kind === 'select') {
                    $fieldRules[] = 'string';
                    if (is_array($field->meta['options'] ?? null)) {
                        $options = array_values(array_filter($field->meta['options'], 'is_string'));
                        if ($options !== []) {
                            $fieldRules[] = 'in:'.implode(',', $options);
                        }
                    }
                } elseif ($field->kind === 'media') {
                    $fieldRules[] = 'uuid';
                } elseif (in_array($field->kind, ['media_gallery', 'taxonomy', 'block_slot', 'json'], true)) {
                    $fieldRules[] = 'array';
                } elseif ($field->kind === 'composite_ref') {
                    $fieldRules[] = 'array:'.implode(',', $field->columns);
                } elseif ($field->kind === 'ordered_list') {
                    $fieldRules[] = 'list';
                }
                $rules[$key] = $fieldRules;
            }
            $versions[$v] = $rules;
        }

        return $versions;
    }

    /** @return array<int, list<string>> */
    private function buildReadableFields(TypeDefinition $type, ?SchemaSnapshot $previous): array
    {
        $readable = [];
        for ($v = 1; $v <= $type->schemaVersion; $v++) {
            $list = $this->defaultReadableFields;
            foreach ($type->fields as $field) {
                if ($field->sinceVersion > $v) {
                    continue;
                }
                if ($field->exposeAs !== null) {
                    $list[] = $field->exposeAs;
                }
            }
            $readable[$v] = array_values(array_unique($list));
        }

        if ($previous instanceof SchemaSnapshot && isset($readable[1]) && $previous->schemaVersion === 1) {
            $currentlyExposed = array_fill_keys($readable[1], true);
            $filtered = $this->defaultReadableFields;
            foreach ($previous->exposedFields as $prevField) {
                if (isset($currentlyExposed[$prevField])) {
                    $filtered[] = $prevField;
                }
            }
            foreach ($readable[1] as $curField) {
                if (! in_array($curField, $filtered, true)) {
                    $filtered[] = $curField;
                }
            }
            $readable[1] = array_values(array_unique($filtered));
        }

        return $readable;
    }

    /**
     * @param  list<array<string, mixed>>  $diff
     * @return list<array<string, mixed>>
     */
    private function buildAffectedViews(TypeDefinition $type, array $diff): array
    {
        $addedExposed = [];
        $hiddenExposed = [];
        $changedLabels = [];
        foreach ($diff as $item) {
            if (($item['op'] ?? '') === 'add_field' && isset($item['exposeAs']) && is_string($item['exposeAs'])) {
                $addedExposed[] = $item['exposeAs'];
            } elseif (($item['op'] ?? '') === 'exposure_change') {
                if (isset($item['from']) && is_string($item['from']) && ($item['to'] ?? null) === null) {
                    $hiddenExposed[] = $item['from'];
                } elseif (isset($item['to']) && is_string($item['to'])) {
                    $addedExposed[] = $item['to'];
                }
            } elseif (($item['op'] ?? '') === 'rename_label_only') {
                $changedLabels[] = (string) $item['fieldId'];
            }
        }

        $report = [];
        foreach ($type->views as $view) {
            $optional = $view['optionalFields'];
            $required = $view['requiredFields'];
            $allViewFields = array_values(array_unique([...$required, ...$optional]));
            $matchedAdded = array_values(array_intersect($addedExposed, $optional));
            $matchedHidden = array_values(array_intersect($hiddenExposed, $allViewFields));
            $report[] = [
                'view' => $view['view'],
                'kind' => $view['kind'],
                'variants' => $view['variants'],
                'requiredFields' => $required,
                'optionalFields' => $optional,
                'addedExposedFields' => $matchedAdded,
                'hiddenExposedFields' => $matchedHidden,
                'labelChanges' => $changedLabels,
                'backwardCompatible' => array_intersect($hiddenExposed, $required) === [],
                'reviewRequired' => $matchedAdded !== [] || $matchedHidden !== [] || $changedLabels !== [],
            ];
        }

        return $report;
    }

    /**
     * @param  array<int, array<string, list<string>>>  $formRules
     * @param  array<int, list<string>>  $readableFields
     * @param  list<array<string, mixed>>  $affectedViews
     */
    private function renderGeneratedFields(
        TypeDefinition $type,
        SchemaSnapshot $lock,
        array $formRules,
        array $readableFields,
        array $affectedViews,
    ): string {
        $columnsByVersion = [];
        for ($v = 1; $v <= $type->schemaVersion; $v++) {
            $cols = ['installation_id', 'site_id', 'id', 'locale', 'version'];
            foreach ($type->fields as $field) {
                if ($field->sinceVersion > $v || $field->kind === 'ordered_list') {
                    continue;
                }
                foreach ($field->columns as $c) {
                    $cols[] = $c;
                }
            }
            $columnsByVersion[$v] = array_values(array_unique($cols));
        }

        $className = $this->generatedClassName ?? self::defaultClassName($type->typeKey);
        $colsExport = self::cleanVarExport($columnsByVersion);
        $readableExport = self::cleanVarExport($readableFields);
        $rulesExport = self::cleanVarExport($formRules);
        $viewsExport = self::cleanVarExport($affectedViews);
        $digest = $lock->digest;
        $version = $type->schemaVersion;

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$this->generatedNamespace};

use InvalidArgumentException;

/**
 * Generated by FlexCMS\Content\Blueprints\Compiler\CompileType from '{$type->typeKey}'.
 * Do not edit manually; manual logic belongs outside generated files.
 */
final class {$className}
{
    public const int LATEST_VERSION = {$version};
    public const string SCHEMA_DIGEST = '{$digest}';

    /** @var array<int, list<string>> */
    private const array COLUMNS = {$colsExport};

    /** @var array<int, list<string>> */
    private const array READABLE = {$readableExport};

    /** @var array<int, array<string, list<string>>> */
    private const array FORM_RULES = {$rulesExport};

    /** @var list<array<string, mixed>> */
    private const array AFFECTED_VIEWS = {$viewsExport};

    /** @return list<string> */
    public static function columns(int \$version = self::LATEST_VERSION): array
    {
        if (! isset(self::COLUMNS[\$version])) {
            throw new InvalidArgumentException("Unsupported schema version: {\$version}");
        }

        return self::COLUMNS[\$version];
    }

    /** @return list<string> */
    public static function readable(int \$version = self::LATEST_VERSION): array
    {
        if (! isset(self::READABLE[\$version])) {
            throw new InvalidArgumentException("Unsupported schema version: {\$version}");
        }

        return self::READABLE[\$version];
    }

    /** @return array<string, list<string>> */
    public static function formRules(int \$version = self::LATEST_VERSION): array
    {
        if (! isset(self::FORM_RULES[\$version])) {
            throw new InvalidArgumentException("Unsupported schema version: {\$version}");
        }

        return self::FORM_RULES[\$version];
    }

    /** @return list<array<string, mixed>> */
    public static function affectedViews(): array
    {
        return self::AFFECTED_VIEWS;
    }
}

PHP;
    }

    private static function defaultClassName(string $typeKey): string
    {
        $parts = preg_split('/[^a-zA-Z0-9]+/', $typeKey);
        $studly = implode('', array_map('ucfirst', array_filter($parts !== false ? $parts : [], static fn (string $p): bool => $p !== '')));

        return ($studly !== '' ? $studly : 'Blueprint').'Fields';
    }

    private static function cleanVarExport(mixed $value): string
    {
        $exported = var_export($value, true);
        $lines = explode("\n", $exported);

        return implode("\n", array_map(static fn (string $line): string => rtrim($line, " \t"), $lines));
    }
}
