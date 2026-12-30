<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints;

/**
 * Deterministic code generator emitting strictly typed PHP 8.5 readonly DTO classes
 * and JSON Schema (Draft 2020-12) documents directly from code-first {@see TypeDefinition} blueprints.
 */
final readonly class BlueprintTypeGenerator
{
    public function classNameFor(TypeDefinition $definition): string
    {
        $split = preg_split('/[^a-zA-Z0-9]+/', $definition->typeKey);
        $segments = is_array($split) ? $split : [];
        $studly = implode('', array_map(
            static fn (string $seg): string => $seg !== '' ? ucfirst(strtolower($seg)) : '',
            $segments,
        ));

        return ($studly !== '' ? $studly : 'Content').'Data';
    }

    public function generatePhpDto(
        TypeDefinition $definition,
        string $namespace = 'Studio\\ContentTypes\\Generated',
    ): string {
        $className = $this->classNameFor($definition);
        $usesDateTime = false;
        $properties = [];
        $fromArrayLines = [];
        $toArrayLines = [];
        $docParams = [];

        foreach ($definition->fields as $field) {
            $propName = $this->propertyName($field);
            $rawKey = $field->exposeAs ?? $field->column ?? $propName;
            [$phpType, $docType, $fromExpr, $toExpr, $needsDateTime] = $this->mapFieldToPhp($field, $rawKey);
            if ($needsDateTime) {
                $usesDateTime = true;
            }
            if ($docType !== null) {
                $docParams[] = "     * @param  {$docType}  \${$propName}";
            }
            $default = $field->nullable ? ' = null' : '';
            $properties[] = "        public {$phpType} \${$propName}{$default},";
            $fromArrayLines[] = "            {$propName}: {$fromExpr},";
            $toArrayLines[] = "            '{$rawKey}' => {$toExpr},";
        }

        $imports = $usesDateTime ? "use DateTimeImmutable;\n\n" : '';
        $ctorDoc = $docParams !== []
            ? "    /**\n".implode("\n", $docParams)."\n     */\n"
            : '';
        $propsBlock = $properties !== [] ? "\n".implode("\n", $properties)."\n    " : '';
        $fromBlock = $fromArrayLines !== [] ? "\n".implode("\n", $fromArrayLines)."\n        " : '';
        $toBlock = $toArrayLines !== [] ? "\n".implode("\n", $toArrayLines)."\n        " : '';
        $kind = $definition->contentKind->value;

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

{$imports}/**
 * Generated typed DTO for blueprint `{$definition->typeKey}` (kind: {$kind}, schema v{$definition->schemaVersion}).
 */
final readonly class {$className}
{
{$ctorDoc}    public function __construct({$propsBlock}) {}

    /** @param array<string, mixed> \$data */
    public static function fromArray(array \$data): self
    {
        return new self({$fromBlock});
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [{$toBlock}];
    }
}

PHP;
    }

    /**
     * Generates a Draft 2020-12 JSON Schema object for the blueprint.
     *
     * @return array<string, mixed>
     */
    public function generateJsonSchema(TypeDefinition $definition): array
    {
        $properties = [];
        $required = [];

        foreach ($definition->fields as $field) {
            $key = $field->exposeAs ?? $field->column ?? $this->propertyName($field);
            $schema = $this->mapFieldToJsonSchema($field);
            if ($field->label !== '') {
                $schema['title'] = $field->label;
            }
            if ($field->nullable && isset($schema['type']) && is_string($schema['type'])) {
                $schema['type'] = [$schema['type'], 'null'];
            }
            $properties[$key] = $schema;

            if ($field->requiredOnCreate || ! $field->nullable) {
                $required[] = $key;
            }
        }

        $out = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            '$id' => 'urn:flexcms:blueprint:'.$definition->typeKey.':v'.$definition->schemaVersion,
            'title' => $definition->label !== '' ? $definition->label : $definition->typeKey,
            'type' => 'object',
            'x-content-kind' => $definition->contentKind->value,
            'x-schema-version' => $definition->schemaVersion,
            'properties' => $properties === [] ? (object) [] : $properties,
            'additionalProperties' => false,
        ];
        if ($definition->description !== '') {
            $out['description'] = $definition->description;
        }
        if ($definition->routePattern !== null) {
            $out['x-route-pattern'] = $definition->routePattern;
        }
        if ($required !== []) {
            $out['required'] = $required;
        }

        return $out;
    }

    private function propertyName(Field $field): string
    {
        $idParts = explode('.', $field->id);
        $base = $field->exposeAs ?? $field->column ?? ($idParts[array_key_last($idParts)] ?? $field->id);
        $split = preg_split('/[^a-zA-Z0-9]+/', $base);
        $parts = is_array($split) ? $split : [];
        $camel = '';
        foreach ($parts as $idx => $part) {
            if ($part === '') {
                continue;
            }
            $camel .= $idx === 0 ? lcfirst($part) : ucfirst($part);
        }

        return $camel !== '' && ctype_alpha($camel[0]) ? $camel : 'field_'.preg_replace('/[^a-zA-Z0-9_]/', '_', $base);
    }

    /**
     * @return array{0: string, 1: ?string, 2: string, 3: string, 4: bool}
     */
    private function mapFieldToPhp(Field $field, string $rawKey): array
    {
        $nullable = $field->nullable;
        $prefix = $nullable ? '?' : '';
        $prop = $this->propertyName($field);

        return match ($field->kind) {
            'integer' => [
                $prefix.'int',
                null,
                $nullable
                    ? "isset(\$data['{$rawKey}']) && is_numeric(\$data['{$rawKey}']) ? (int) \$data['{$rawKey}'] : null"
                    : "is_numeric(\$data['{$rawKey}'] ?? null) ? (int) \$data['{$rawKey}'] : 0",
                "\$this->{$prop}",
                false,
            ],
            'decimal' => [
                $prefix.'float',
                null,
                $nullable
                    ? "isset(\$data['{$rawKey}']) && is_numeric(\$data['{$rawKey}']) ? (float) \$data['{$rawKey}'] : null"
                    : "is_numeric(\$data['{$rawKey}'] ?? null) ? (float) \$data['{$rawKey}'] : 0.0",
                "\$this->{$prop}",
                false,
            ],
            'boolean' => [
                $prefix.'bool',
                null,
                $nullable
                    ? "isset(\$data['{$rawKey}']) ? (bool) \$data['{$rawKey}'] : null"
                    : "(bool) (\$data['{$rawKey}'] ?? false)",
                "\$this->{$prop}",
                false,
            ],
            'datetime' => [
                $prefix.'DateTimeImmutable',
                null,
                $nullable
                    ? "is_string(\$data['{$rawKey}'] ?? null) && \$data['{$rawKey}'] !== '' ? new DateTimeImmutable(\$data['{$rawKey}']) : null"
                    : "new DateTimeImmutable(is_string(\$data['{$rawKey}'] ?? null) ? \$data['{$rawKey}'] : 'now')",
                $nullable ? "\$this->{$prop}?->format(DATE_ATOM)" : "\$this->{$prop}->format(DATE_ATOM)",
                true,
            ],
            'media_gallery', 'taxonomy', 'ordered_list' => [
                $prefix.'array',
                $nullable ? '?list<string>' : 'list<string>',
                $nullable
                    ? "is_array(\$data['{$rawKey}'] ?? null) ? array_values(array_map('strval', \$data['{$rawKey}'])) : null"
                    : "is_array(\$data['{$rawKey}'] ?? null) ? array_values(array_map('strval', \$data['{$rawKey}'])) : []",
                "\$this->{$prop}",
                false,
            ],
            'block_slot', 'json', 'composite_ref' => [
                $prefix.'array',
                $nullable ? '?array<string, mixed>' : 'array<string, mixed>',
                $nullable
                    ? "is_array(\$data['{$rawKey}'] ?? null) ? \$data['{$rawKey}'] : null"
                    : "is_array(\$data['{$rawKey}'] ?? null) ? \$data['{$rawKey}'] : []",
                "\$this->{$prop}",
                false,
            ],
            default => [
                $prefix.'string',
                null,
                $nullable
                    ? "is_string(\$data['{$rawKey}'] ?? null) ? \$data['{$rawKey}'] : null"
                    : "is_string(\$data['{$rawKey}'] ?? null) ? \$data['{$rawKey}'] : ''",
                "\$this->{$prop}",
                false,
            ],
        };
    }

    /** @return array<string, mixed> */
    private function mapFieldToJsonSchema(Field $field): array
    {
        if ($field->kind === 'json' && is_array($field->meta['schema'] ?? null)) {
            /** @var array<string, mixed> $custom */
            $custom = [];
            foreach ($field->meta['schema'] as $k => $v) {
                $custom[(string) $k] = $v;
            }

            return $custom;
        }

        return match ($field->kind) {
            'integer' => array_filter([
                'type' => 'integer',
                'minimum' => $field->rangeMin,
                'maximum' => $field->rangeMax,
            ], static fn (mixed $v): bool => $v !== null),
            'decimal' => ['type' => 'number'],
            'boolean' => ['type' => 'boolean'],
            'datetime' => ['type' => 'string', 'format' => 'date-time'],
            'media' => ['type' => 'string', 'format' => 'uuid'],
            'slug' => array_filter([
                'type' => 'string',
                'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
                'maxLength' => $field->max,
            ], static fn (mixed $v): bool => $v !== null),
            'select' => array_filter([
                'type' => 'string',
                'enum' => is_array($field->meta['options'] ?? null) ? array_values($field->meta['options']) : null,
                'maxLength' => $field->max,
            ], static fn (mixed $v): bool => $v !== null),
            'media_gallery' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'format' => 'uuid'],
                'maxItems' => is_int($field->meta['maxItems'] ?? null) ? $field->meta['maxItems'] : 24,
            ],
            'taxonomy' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'x-taxonomy' => is_string($field->meta['taxonomyKey'] ?? null) ? $field->meta['taxonomyKey'] : '',
            ],
            'ordered_list' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'block_slot', 'composite_ref', 'json' => ['type' => 'object'],
            default => array_filter([
                'type' => 'string',
                'maxLength' => $field->max,
            ], static fn (mixed $v): bool => $v !== null),
        };
    }
}
