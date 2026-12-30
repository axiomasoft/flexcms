<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use InvalidArgumentException;

/**
 * Fail-closed recursive JSON Schema Draft 2020-12 boundary validator (S11).
 *
 * Rejects forbidden identity/context fields, open input objects lacking
 * `additionalProperties: false`, and unmarked `type: number` leaves at any depth.
 */
final readonly class RecursiveBoundarySchemaValidator
{
    private const array MAP_KEYWORDS = [
        'patternProperties',
        '$defs',
        'definitions',
        'dependentSchemas',
    ];

    private const array SINGLE_SCHEMA_KEYWORDS = [
        'unevaluatedProperties',
        'unevaluatedItems',
        'contains',
        'propertyNames',
        'not',
        'if',
        'then',
        'else',
    ];

    private const array LIST_SCHEMA_KEYWORDS = [
        'prefixItems',
        'oneOf',
        'anyOf',
        'allOf',
    ];

    /**
     * @param  array<string, mixed>  $schema
     */
    public function validate(
        array $schema,
        BoundarySchemaPolicy $policy,
        bool $isInput = true,
        string $pointer = '#',
    ): void {
        if ($this->hasNumberType($schema)) {
            $markerValue = $schema[$policy->nonMonetaryNumberMarker] ?? false;
            if ($markerValue !== true) {
                throw new InvalidArgumentException(sprintf(
                    'Boundary schema violation at "%s": JSON Schema type "number" is forbidden without "%s: true".',
                    $pointer,
                    $policy->nonMonetaryNumberMarker,
                ));
            }
        }

        if ($isInput && $policy->requireAdditionalPropertiesFalseOnInput && $this->isObjectNode($schema)) {
            if (! array_key_exists('additionalProperties', $schema) || $schema['additionalProperties'] !== false) {
                throw new InvalidArgumentException(sprintf(
                    'Boundary schema violation at "%s": input object schema must declare "additionalProperties: false".',
                    $pointer,
                ));
            }
        }

        if (array_key_exists('properties', $schema)) {
            $properties = $schema['properties'];
            if (! is_array($properties)) {
                throw new InvalidArgumentException(sprintf(
                    'Boundary schema violation at "%s": "properties" must be a JSON object map.',
                    self::appendPointer($pointer, ['properties']),
                ));
            }

            foreach ($properties as $propKey => $propSchema) {
                $propName = (string) $propKey;
                $propPointer = self::appendPointer($pointer, ['properties', $propName]);

                if ($policy->isForbiddenField($propName)) {
                    throw new InvalidArgumentException(sprintf(
                        'Boundary schema violation at "%s": forbidden context/identity field "%s" must not appear in boundary DTOs.',
                        $propPointer,
                        $propName,
                    ));
                }

                $this->validateSubschema($propSchema, $policy, $isInput, $propPointer);
            }
        }

        foreach (self::MAP_KEYWORDS as $keyword) {
            if (! array_key_exists($keyword, $schema)) {
                continue;
            }

            $map = $schema[$keyword];
            if (! is_array($map)) {
                throw new InvalidArgumentException(sprintf(
                    'Boundary schema violation at "%s": "%s" must be an object map of schemas.',
                    self::appendPointer($pointer, [$keyword]),
                    $keyword,
                ));
            }

            foreach ($map as $entryKey => $subSchema) {
                $subPointer = self::appendPointer($pointer, [$keyword, (string) $entryKey]);
                $this->validateSubschema($subSchema, $policy, $isInput, $subPointer);
            }
        }

        if (array_key_exists('additionalProperties', $schema) && is_array($schema['additionalProperties'])) {
            /** @var array<string, mixed> $additionalSchema */
            $additionalSchema = $schema['additionalProperties'];
            $this->validate(
                $additionalSchema,
                $policy,
                $isInput,
                self::appendPointer($pointer, ['additionalProperties']),
            );
        }

        if (array_key_exists('items', $schema)) {
            $items = $schema['items'];
            if (is_array($items)) {
                if ($items !== [] && array_is_list($items)) {
                    foreach ($items as $idx => $itemSchema) {
                        $this->validateSubschema(
                            $itemSchema,
                            $policy,
                            $isInput,
                            self::appendPointer($pointer, ['items', (string) $idx]),
                        );
                    }
                } else {
                    /** @var array<string, mixed> $itemsSchema */
                    $itemsSchema = $items;
                    $this->validate(
                        $itemsSchema,
                        $policy,
                        $isInput,
                        self::appendPointer($pointer, ['items']),
                    );
                }
            } else {
                $this->validateSubschema($items, $policy, $isInput, self::appendPointer($pointer, ['items']));
            }
        }

        foreach (self::SINGLE_SCHEMA_KEYWORDS as $keyword) {
            if (! array_key_exists($keyword, $schema)) {
                continue;
            }

            $sub = $schema[$keyword];
            if (is_array($sub)) {
                /** @var array<string, mixed> $subSchema */
                $subSchema = $sub;
                $this->validate($subSchema, $policy, $isInput, self::appendPointer($pointer, [$keyword]));
            } elseif (is_bool($sub)) {
                $this->validateSubschema($sub, $policy, $isInput, self::appendPointer($pointer, [$keyword]));
            }
        }

        foreach (self::LIST_SCHEMA_KEYWORDS as $keyword) {
            if (! array_key_exists($keyword, $schema)) {
                continue;
            }

            $list = $schema[$keyword];
            if (! is_array($list) || ! array_is_list($list)) {
                throw new InvalidArgumentException(sprintf(
                    'Boundary schema violation at "%s": "%s" must be a non-associative list of subschemas.',
                    self::appendPointer($pointer, [$keyword]),
                    $keyword,
                ));
            }

            foreach ($list as $index => $subSchema) {
                $subPointer = self::appendPointer($pointer, [$keyword, (string) $index]);
                $this->validateSubschema($subSchema, $policy, $isInput, $subPointer);
            }
        }
    }

    private function validateSubschema(
        mixed $subSchema,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        string $pointer,
    ): void {
        if (is_array($subSchema)) {
            /** @var array<string, mixed> $typedSchema */
            $typedSchema = $subSchema;
            $this->validate($typedSchema, $policy, $isInput, $pointer);

            return;
        }

        if ($subSchema === false) {
            return;
        }

        if ($subSchema === true && $isInput) {
            throw new InvalidArgumentException(sprintf(
                'Boundary schema violation at "%s": unconstrained boolean "true" subschema is forbidden on input.',
                $pointer,
            ));
        }

        if (! is_bool($subSchema)) {
            throw new InvalidArgumentException(sprintf(
                'Boundary schema violation at "%s": expected a schema object, got %s.',
                $pointer,
                get_debug_type($subSchema),
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function hasNumberType(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        if ($type === 'number') {
            return true;
        }

        if (is_array($type)) {
            return in_array('number', $type, true);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function isObjectNode(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        if ($type === 'object') {
            return true;
        }

        if (is_array($type) && in_array('object', $type, true)) {
            return true;
        }

        return array_key_exists('properties', $schema)
            || array_key_exists('patternProperties', $schema)
            || array_key_exists('required', $schema);
    }

    /**
     * @param  list<string>  $segments
     */
    private static function appendPointer(string $base, array $segments): string
    {
        $escaped = array_map(
            static fn (string $segment): string => str_replace(['~', '/'], ['~0', '~1'], $segment),
            $segments,
        );

        return rtrim($base, '/').'/'.implode('/', $escaped);
    }
}
