<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas;

use FlexCMS\CustomFields\Enums\FieldVisibility;

/**
 * Generates JSON Schema 2020-12 documents from custom field definitions with visibility filtering.
 */
final readonly class JsonSchemaExporter
{
    /**
     * @param  list<array{key: string, type: string, required?: bool, visibility?: FieldVisibility|string, description?: string, enum?: list<mixed>}>  $fields
     * @return array<string, mixed>
     */
    public function export(string $entity, array $fields, bool $publicOnly = false): array
    {
        $properties = [];
        $required = [];

        foreach ($fields as $field) {
            $rawVisibility = $field['visibility'] ?? FieldVisibility::Internal;
            $visibility = $rawVisibility instanceof FieldVisibility
                ? $rawVisibility
                : FieldVisibility::from($rawVisibility);

            if ($publicOnly && ! $visibility->isVisibleToGuest()) {
                continue;
            }
            if ($visibility === FieldVisibility::Secret) {
                continue;
            }

            $key = $field['key'];
            $schema = ['type' => $this->mapJsonType($field['type'])];
            if (isset($field['description']) && $field['description'] !== '') {
                $schema['description'] = $field['description'];
            }
            if (isset($field['enum'])) {
                $schema['enum'] = $field['enum'];
            }
            $schema['x-visibility'] = $visibility->value;

            $properties[$key] = $schema;
            if (($field['required'] ?? false) === true) {
                $required[] = $key;
            }
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => $entity,
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => (object) $properties,
            'required' => $required,
        ];
    }

    private function mapJsonType(string $type): string
    {
        return match ($type) {
            'int', 'integer' => 'integer',
            'float', 'decimal', 'number' => 'number',
            'bool', 'boolean' => 'boolean',
            'array', 'list' => 'array',
            'object', 'json' => 'object',
            default => 'string',
        };
    }
}
