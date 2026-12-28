<?php

declare(strict_types=1);

namespace Studio\Pickup\Types;

use Studio\Pickup\Exceptions\SchemaCompileException;

/**
 * Immutable code-first field definition with stable ID, storage mapping,
 * validation constraints, and explicit public projection opt-in.
 */
final readonly class Field
{
    /**
     * Forbidden operational Shipping / Commerce column or field names that must never
     * be mixed into Studio Pickup editorial cards.
     *
     * @var list<string>
     */
    public const array FORBIDDEN_SHIPPING_NAMES = [
        'price',
        'price_minor',
        'minor',
        'currency',
        'tariff',
        'delivery_fee',
        'shipping_fee',
        'shipping_address',
        'shipping_status',
        'shipping_state',
        'execution_address',
        'stock',
        'on_hand',
        'reserved',
        'order_id',
        'checkout_id',
        'quote_id',
    ];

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
    ) {
        self::validate($this);
    }

    public static function text(string $id, string $column, int $max): self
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
        );
    }

    public static function integer(string $id, string $column, ?int $min = null, ?int $max = null, ?string $unit = null): self
    {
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
        );
    }

    public static function reference(string $id, string $column, string $targetTable, int $max = 96): self
    {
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
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $meta
     */
    public static function compositeRef(string $id, array $columns, array $meta = []): self
    {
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
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $meta
     */
    public static function orderedList(string $id, string $childTable, array $columns, array $meta = []): self
    {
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
        );
    }

    public function label(string $label): self
    {
        return $this->cloneWith(['label' => $label]);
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

    /**
     * Used strictly to represent forbidden implicit exposure attempts in negative tests.
     */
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

    private static function validate(self $field): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $field->id) !== 1) {
            throw new SchemaCompileException(
                'invalid_field_id',
                "Field ID '{$field->id}' must be a stable dot-separated lowercase identifier.",
                ['fieldId' => $field->id],
            );
        }

        $segments = explode('.', $field->id);
        $leaf = end($segments);
        $namesToCheck = array_filter([
            $leaf,
            $field->column,
            $field->exposeAs,
            ...$field->columns,
        ], static fn (mixed $v): bool => is_string($v) && $v !== '');

        foreach ($namesToCheck as $name) {
            $lower = strtolower($name);
            if (in_array($lower, self::FORBIDDEN_SHIPPING_NAMES, true)
                || str_starts_with($lower, 'shipping_')
                || str_starts_with($lower, 'commerz_')
                || str_starts_with($lower, 'checkout_')
                || str_starts_with($lower, 'tariff_')) {
                throw new SchemaCompileException(
                    'shipping_coupling_forbidden',
                    "Field '{$field->id}' references forbidden Shipping/Commerce attribute '{$name}'.",
                    ['fieldId' => $field->id, 'attribute' => $name],
                );
            }
        }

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
