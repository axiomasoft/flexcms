<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints;

use FlexCMS\Content\Enums\ContentKind;
use JsonSerializable;

final readonly class TypeDefinition implements JsonSerializable
{
    /**
     * @param  list<Field>  $fields
     * @param  list<string>  $tables
     * @param  list<array{name: string, table: string, columns: list<string>}>  $indexes
     * @param  list<array{table: string, name: string, kind: string, expression: string}>  $constraints
     * @param  list<array{view: string, kind: string, variants: list<string>, requiredFields: list<string>, optionalFields: list<string>}>  $views
     */
    public function __construct(
        public string $typeKey,
        public string $package,
        public string $tablePrefix,
        public string $primaryTable,
        public int $schemaVersion,
        public array $fields,
        public array $tables,
        public array $indexes = [],
        public array $constraints = [],
        public array $views = [],
        public ContentKind $contentKind = ContentKind::Collection,
        public ?string $routePattern = null,
        public string $label = '',
        public string $description = '',
    ) {}

    public function fieldById(string $id): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->id === $id) {
                return $field;
            }
        }

        return null;
    }

    /** @return list<string> */
    public function exposedFields(): array
    {
        $exposed = [];
        foreach ($this->fields as $field) {
            if ($field->exposeAs !== null) {
                $exposed[] = $field->exposeAs;
            }
        }

        return $exposed;
    }

    /** @param list<Field> $fields */
    public function withFields(array $fields, ?int $schemaVersion = null): self
    {
        return new self(
            typeKey: $this->typeKey,
            package: $this->package,
            tablePrefix: $this->tablePrefix,
            primaryTable: $this->primaryTable,
            schemaVersion: $schemaVersion ?? $this->schemaVersion,
            fields: $fields,
            tables: $this->tables,
            indexes: $this->indexes,
            constraints: $this->constraints,
            views: $this->views,
            contentKind: $this->contentKind,
            routePattern: $this->routePattern,
            label: $this->label,
            description: $this->description,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'typeKey' => $this->typeKey,
            'package' => $this->package,
            'tablePrefix' => $this->tablePrefix,
            'primaryTable' => $this->primaryTable,
            'schemaVersion' => $this->schemaVersion,
            'contentKind' => $this->contentKind->value,
            'routePattern' => $this->routePattern,
            'label' => $this->label !== '' ? $this->label : $this->typeKey,
            'description' => $this->description,
            'fields' => array_map(static fn (Field $f): array => $f->toArray(), $this->fields),
            'tables' => $this->tables,
            'indexes' => $this->indexes,
            'constraints' => $this->constraints,
            'views' => $this->views,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
