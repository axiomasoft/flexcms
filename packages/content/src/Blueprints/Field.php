<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints;

use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;

/**
 * Immutable code-first field definition with stable ID, storage mapping,
 * validation constraints, and explicit public projection opt-in.
 */
final readonly class Field
{
    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $id,
        public string $kind,
        public ?string $column = null,
        public array $columns = [],
        public ?string $storageType = null,
        public ?int $max = null,
        public string $label = '',
        public bool $requiredOnCreate = false,
        public bool $nullable = true,
        public bool $nullableDuringTransition = false,
        public ?string $exposeAs = null,
        public bool $implicitExpose = false,
        public ?string $collation = null,
        public ?string $checkName = null,
        public ?string $checkExpression = null,
        public ?string $targetTable = null,
        public ?string $childTable = null,
        public ?string $unit = null,
        public ?int $rangeMin = null,
        public ?int $rangeMax = null,
        public int $sinceVersion = 1,
        public bool $localized = true,
        public array $meta = [],
        ?FieldNamePolicy $namePolicy = null,
    ) {
        self::validate($this, $namePolicy ?? FieldNamePolicy::none());
    }

    public static function text(string $id, string $column, int $max, ?FieldNamePolicy $namePolicy = null): self
    {
        return new self(
            id: $id,
            kind: 'text',
            column: $column,
            columns: [$column],
            storageType: 'varchar',
            max: $max,
            label: $id,
            nullable: true,
            namePolicy: $namePolicy,
        );
    }

    public static function integer(
        string $id,
        string $column,
        ?int $min = null,
        ?int $max = null,
        ?string $unit = null,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'integer',
            column: $column,
            columns: [$column],
            storageType: 'integer',
            max: null,
            label: $id,
            nullable: true,
            unit: $unit,
            rangeMin: $min,
            rangeMax: $max,
            namePolicy: $namePolicy,
        );
    }

    public static function reference(
        string $id,
        string $column,
        string $targetTable,
        int $max = 96,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'reference',
            column: $column,
            columns: [$column],
            storageType: 'varchar',
            max: $max,
            label: $id,
            nullable: false,
            collation: 'C',
            targetTable: $targetTable,
            namePolicy: $namePolicy,
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $meta
     */
    public static function compositeRef(
        string $id,
        array $columns,
        array $meta = [],
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'composite_ref',
            column: null,
            columns: $columns,
            storageType: 'composite_varchar',
            max: null,
            label: $id,
            nullable: true,
            meta: $meta,
            namePolicy: $namePolicy,
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $meta
     */
    public static function orderedList(
        string $id,
        string $childTable,
        array $columns,
        array $meta = [],
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'ordered_list',
            column: null,
            columns: $columns,
            storageType: 'child_table',
            max: null,
            label: $id,
            nullable: false,
            childTable: $childTable,
            meta: $meta,
            namePolicy: $namePolicy,
        );
    }

    public static function slug(
        string $id,
        string $column,
        int $max = 120,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'slug',
            column: $column,
            columns: [$column],
            storageType: 'varchar',
            max: $max,
            label: $id,
            nullable: false,
            collation: 'C',
            namePolicy: $namePolicy,
        );
    }

    public static function richText(
        string $id,
        string $column,
        int $max = 65535,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'rich_text',
            column: $column,
            columns: [$column],
            storageType: 'text',
            max: $max,
            label: $id,
            nullable: true,
            namePolicy: $namePolicy,
        );
    }

    /**
     * @param  list<string>  $allowedBlocks
     */
    public static function blockSlot(
        string $id,
        string $column,
        array $allowedBlocks = [],
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'block_slot',
            column: $column,
            columns: [$column],
            storageType: 'jsonb',
            max: null,
            label: $id,
            nullable: true,
            meta: ['allowedBlocks' => $allowedBlocks],
            namePolicy: $namePolicy,
        );
    }

    public static function decimal(
        string $id,
        string $column,
        int $precision = 12,
        int $scale = 2,
        ?string $unit = null,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        if ($precision < 1 || $scale < 0 || $scale > $precision) {
            throw new SchemaCompileException(
                'invalid_decimal_spec',
                "Decimal field '{$id}' requires 0 <= scale <= precision.",
                ['fieldId' => $id, 'precision' => $precision, 'scale' => $scale],
            );
        }

        return new self(
            id: $id,
            kind: 'decimal',
            column: $column,
            columns: [$column],
            storageType: 'numeric',
            max: null,
            label: $id,
            nullable: true,
            unit: $unit,
            meta: ['precision' => $precision, 'scale' => $scale],
            namePolicy: $namePolicy,
        );
    }

    public static function boolean(
        string $id,
        string $column,
        bool $default = false,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'boolean',
            column: $column,
            columns: [$column],
            storageType: 'boolean',
            max: null,
            label: $id,
            nullable: false,
            localized: false,
            meta: ['default' => $default],
            namePolicy: $namePolicy,
        );
    }

    public static function datetime(
        string $id,
        string $column,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'datetime',
            column: $column,
            columns: [$column],
            storageType: 'timestamptz',
            max: null,
            label: $id,
            nullable: true,
            localized: false,
            namePolicy: $namePolicy,
        );
    }

    /**
     * @param  list<string>  $options
     */
    public static function select(
        string $id,
        string $column,
        array $options,
        int $max = 64,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        $cleanOptions = array_values(array_unique(array_filter(
            $options,
            static fn (string $v): bool => trim($v) !== '',
        )));
        if ($cleanOptions === []) {
            throw new SchemaCompileException(
                'invalid_select_options',
                "Select field '{$id}' requires at least one non-empty option.",
                ['fieldId' => $id],
            );
        }

        return new self(
            id: $id,
            kind: 'select',
            column: $column,
            columns: [$column],
            storageType: 'varchar',
            max: $max,
            label: $id,
            nullable: true,
            localized: false,
            meta: ['options' => $cleanOptions],
            namePolicy: $namePolicy,
        );
    }

    /**
     * @param  list<string>  $allowedKinds
     */
    public static function media(
        string $id,
        string $column,
        array $allowedKinds = ['image'],
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'media',
            column: $column,
            columns: [$column],
            storageType: 'uuid',
            max: null,
            label: $id,
            nullable: true,
            localized: false,
            meta: ['allowedKinds' => $allowedKinds],
            namePolicy: $namePolicy,
        );
    }

    public static function mediaGallery(
        string $id,
        string $column,
        int $maxItems = 24,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'media_gallery',
            column: $column,
            columns: [$column],
            storageType: 'jsonb',
            max: null,
            label: $id,
            nullable: true,
            localized: false,
            meta: ['maxItems' => max(1, $maxItems)],
            namePolicy: $namePolicy,
        );
    }

    public static function taxonomy(
        string $id,
        string $column,
        string $taxonomyKey,
        bool $multiple = true,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        if (trim($taxonomyKey) === '') {
            throw new SchemaCompileException(
                'invalid_taxonomy_key',
                "Taxonomy field '{$id}' requires a non-empty taxonomyKey.",
                ['fieldId' => $id],
            );
        }

        return new self(
            id: $id,
            kind: 'taxonomy',
            column: $column,
            columns: [$column],
            storageType: 'jsonb',
            max: null,
            label: $id,
            nullable: true,
            localized: false,
            meta: ['taxonomyKey' => $taxonomyKey, 'multiple' => $multiple],
            namePolicy: $namePolicy,
        );
    }

    /**
     * @param  ?array<string, mixed>  $jsonSchema
     */
    public static function json(
        string $id,
        string $column,
        ?array $jsonSchema = null,
        ?FieldNamePolicy $namePolicy = null,
    ): self {
        return new self(
            id: $id,
            kind: 'json',
            column: $column,
            columns: [$column],
            storageType: 'jsonb',
            max: null,
            label: $id,
            nullable: true,
            meta: $jsonSchema !== null ? ['schema' => $jsonSchema] : [],
            namePolicy: $namePolicy,
        );
    }

    public function label(string $label): self
    {
        return $this->cloneWith(['label' => $label]);
    }

    public function localized(bool $localized = true): self
    {
        return $this->cloneWith(['localized' => $localized]);
    }

    /** @param array<string, mixed> $meta */
    public function withMeta(array $meta): self
    {
        return $this->cloneWith(['meta' => array_merge($this->meta, $meta)]);
    }

    public function requiredOnCreate(bool $required = true): self
    {
        return $this->cloneWith(['requiredOnCreate' => $required]);
    }

    public function notNull(): self
    {
        return $this->cloneWith(['nullable' => false, 'nullableDuringTransition' => false]);
    }

    public function nullable(bool $nullable = true): self
    {
        return $this->cloneWith(['nullable' => $nullable]);
    }

    public function nullableDuringTransition(bool $enabled = true): self
    {
        return $this->cloneWith(['nullable' => true, 'nullableDuringTransition' => $enabled]);
    }

    public function exposeAs(?string $publicName): self
    {
        return $this->cloneWith(['exposeAs' => $publicName, 'implicitExpose' => false]);
    }

    public function hidden(): self
    {
        return $this->cloneWith(['exposeAs' => null, 'implicitExpose' => false]);
    }

    public function withImplicitExposure(bool $implicit = true): self
    {
        return $this->cloneWith(['implicitExpose' => $implicit]);
    }

    public function collation(?string $collation): self
    {
        return $this->cloneWith(['collation' => $collation]);
    }

    public function check(string $name, string $expression): self
    {
        return $this->cloneWith(['checkName' => $name, 'checkExpression' => $expression]);
    }

    public function sinceVersion(int $version): self
    {
        return $this->cloneWith(['sinceVersion' => $version]);
    }

    public function unit(string $unit): self
    {
        return $this->cloneWith(['unit' => $unit]);
    }

    public function range(int $min, int $max): self
    {
        return $this->cloneWith(['rangeMin' => $min, 'rangeMax' => $max]);
    }

    public function assertNamePolicy(FieldNamePolicy $policy): self
    {
        $policy->assertAllowed($this->id, $this->candidateNames());

        return $this;
    }

    /** @return list<string> */
    public function candidateNames(): array
    {
        $segments = explode('.', $this->id);
        $leaf = end($segments);

        return array_values(array_filter([
            $leaf,
            $this->column,
            $this->exposeAs,
            ...$this->columns,
        ], static fn (mixed $v): bool => is_string($v) && $v !== ''));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'kind' => $this->kind,
            'column' => $this->column,
            'columns' => $this->columns,
            'storageType' => $this->storageType,
            'max' => $this->max,
            'label' => $this->label,
            'requiredOnCreate' => $this->requiredOnCreate,
            'nullable' => $this->nullable,
            'nullableDuringTransition' => $this->nullableDuringTransition,
            'exposeAs' => $this->exposeAs,
            'collation' => $this->collation,
            'checkName' => $this->checkName,
            'checkExpression' => $this->checkExpression,
            'targetTable' => $this->targetTable,
            'childTable' => $this->childTable,
            'unit' => $this->unit,
            'rangeMin' => $this->rangeMin,
            'rangeMax' => $this->rangeMax,
            'sinceVersion' => $this->sinceVersion,
            'localized' => $this->localized,
            'meta' => $this->meta,
        ];
        if ($this->implicitExpose) {
            $data['implicitExpose'] = true;
        }

        return $data;
    }

    /** @param array<string, mixed> $overrides */
    private function cloneWith(array $overrides): self
    {
        return new self(
            id: $overrides['id'] ?? $this->id,
            kind: $overrides['kind'] ?? $this->kind,
            column: array_key_exists('column', $overrides) ? $overrides['column'] : $this->column,
            columns: $overrides['columns'] ?? $this->columns,
            storageType: array_key_exists('storageType', $overrides) ? $overrides['storageType'] : $this->storageType,
            max: array_key_exists('max', $overrides) ? $overrides['max'] : $this->max,
            label: $overrides['label'] ?? $this->label,
            requiredOnCreate: $overrides['requiredOnCreate'] ?? $this->requiredOnCreate,
            nullable: $overrides['nullable'] ?? $this->nullable,
            nullableDuringTransition: $overrides['nullableDuringTransition'] ?? $this->nullableDuringTransition,
            exposeAs: array_key_exists('exposeAs', $overrides) ? $overrides['exposeAs'] : $this->exposeAs,
            implicitExpose: $overrides['implicitExpose'] ?? $this->implicitExpose,
            collation: array_key_exists('collation', $overrides) ? $overrides['collation'] : $this->collation,
            checkName: array_key_exists('checkName', $overrides) ? $overrides['checkName'] : $this->checkName,
            checkExpression: array_key_exists('checkExpression', $overrides) ? $overrides['checkExpression'] : $this->checkExpression,
            targetTable: array_key_exists('targetTable', $overrides) ? $overrides['targetTable'] : $this->targetTable,
            childTable: array_key_exists('childTable', $overrides) ? $overrides['childTable'] : $this->childTable,
            unit: array_key_exists('unit', $overrides) ? $overrides['unit'] : $this->unit,
            rangeMin: array_key_exists('rangeMin', $overrides) ? $overrides['rangeMin'] : $this->rangeMin,
            rangeMax: array_key_exists('rangeMax', $overrides) ? $overrides['rangeMax'] : $this->rangeMax,
            sinceVersion: $overrides['sinceVersion'] ?? $this->sinceVersion,
            localized: $overrides['localized'] ?? $this->localized,
            meta: $overrides['meta'] ?? $this->meta,
        );
    }

    private static function validate(self $field, FieldNamePolicy $policy): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $field->id) !== 1) {
            throw new SchemaCompileException(
                'invalid_field_id',
                "Field ID '{$field->id}' must be a stable dot-separated lowercase identifier.",
                ['fieldId' => $field->id],
            );
        }

        $policy->assertAllowed($field->id, $field->candidateNames());

        foreach ($field->columns as $col) {
            if (preg_match('/^[a-z][a-z0-9_]{0,62}$/', $col) !== 1 || strlen($col) > 63) {
                throw new SchemaCompileException(
                    'invalid_identifier',
                    "Column identifier '{$col}' on field '{$field->id}' is invalid or exceeds 63 bytes.",
                    ['fieldId' => $field->id, 'column' => $col],
                );
            }
        }

        if ($field->max !== null && $field->max < 1) {
            throw new SchemaCompileException(
                'invalid_field_max',
                "Field '{$field->id}' max length must be positive.",
                ['fieldId' => $field->id, 'max' => $field->max],
            );
        }

        if ($field->exposeAs !== null && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,62}$/', $field->exposeAs) !== 1) {
            throw new SchemaCompileException(
                'invalid_public_field',
                "Public field projection '{$field->exposeAs}' on '{$field->id}' is invalid.",
                ['fieldId' => $field->id, 'exposeAs' => $field->exposeAs],
            );
        }
    }
}
