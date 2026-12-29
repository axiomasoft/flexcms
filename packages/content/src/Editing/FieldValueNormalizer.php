<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Render\Data\BlockRegistry;

/**
 * Normalizes UI field inputs, resolves block/section schemas, validates explicit overrides,
 * and allocates unique placement IDs for additions and nested copies.
 */
final class FieldValueNormalizer
{
    /**
     * @param  array<string, array<string, mixed>>  $extraBlockSchemas
     */
    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly array $extraBlockSchemas = [],
    ) {}

    /** @return array<string, mixed> */
    public function blockSchema(string $blockType): array
    {
        if (isset($this->extraBlockSchemas[$blockType])) {
            return $this->extraBlockSchemas[$blockType];
        }
        if (isset($this->registry->blocks[$blockType])) {
            return $this->registry->blocks[$blockType]->toEditorDescriptor();
        }

        throw new ContentException('unknown_block', 422, "Unknown block type '{$blockType}'.");
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function collectAllowedSectionFields(): array
    {
        $fields = [];
        $allSchemas = [];
        foreach ($this->registry->blocks as $spec) {
            $allSchemas[] = $spec->toEditorDescriptor();
        }
        foreach ($this->extraBlockSchemas as $schema) {
            $allSchemas[] = $schema;
        }
        foreach ($allSchemas as $schema) {
            foreach ((array) ($schema['fields'] ?? []) as $fieldId => $fieldSpec) {
                if (! is_string($fieldId) || ! is_array($fieldSpec)) {
                    continue;
                }
                if (isset($fieldSpec['allowedLayers']) && is_array($fieldSpec['allowedLayers']) && ! in_array('shared', $fieldSpec['allowedLayers'], true)) {
                    continue;
                }
                /** @var array<string, mixed> $fieldSpec */
                $fields[$fieldId][] = $fieldSpec;
            }
        }

        return $fields;
    }

    /**
     * Coerces string values coming from HTML inputs according to the block field schema.
     *
     * @param  ?array<string, mixed>  $spec
     */
    public static function normalizeUiValue(?array $spec, mixed $value, string $mode = 'local'): mixed
    {
        if ($mode !== 'local' || ! is_string($value) || $spec === null) {
            return $value;
        }
        $type = $spec['type'] ?? '';
        if ($type === 'integer' && preg_match('/^-?[0-9]+$/', $value) === 1) {
            return (int) $value;
        }
        if (in_array($type, ['link', 'image-use', 'list'], true)) {
            try {
                return json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new ContentException('invalid_field', 422, 'Invalid structured field.', previous: $e);
            }
        }

        return $value;
    }

    /**
     * Coerces string values coming from section inputs based on the existing value's PHP type.
     */
    public static function normalizeSectionValue(mixed $existing, mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        if (is_int($existing) && preg_match('/^-?[0-9]+$/', $value) === 1) {
            return (int) $value;
        }
        if (is_bool($existing) && ($value === 'true' || $value === 'false')) {
            return $value === 'true';
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $formFields
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $lockedFields
     * @return array<string, mixed>
     */
    public function extractExplicitOverrides(
        array $formFields,
        array $schema,
        array $lockedFields,
        string $instance,
    ): array {
        $allowed = (array) ($schema['fields'] ?? []);
        $overrides = [];
        foreach ($formFields as $fieldId => $entry) {
            if (! array_key_exists($fieldId, $allowed)) {
                throw new ContentException('unknown_field', 422, "Unknown field '{$fieldId}' on '{$instance}'.");
            }
            if (is_array($entry) && array_key_exists('mode', $entry)) {
                $rawMode = $entry['mode'];
                $mode = is_string($rawMode) ? $rawMode : '';
                if ($mode === 'inherit' || $mode === 'reset') {
                    continue;
                }
                $val = $mode === 'explicit_null' ? null : ($entry['value'] ?? null);
            } else {
                $val = $entry;
            }
            if (array_key_exists($fieldId, $lockedFields)) {
                throw new ContentException('field_locked', 403, "Field '{$fieldId}' is locked in code.");
            }
            if (! FieldSchemaValidator::accepts((array) $allowed[$fieldId], $val)) {
                throw new ContentException('field_out_of_range', 422, "field_out_of_range/local/{$fieldId}");
            }
            $overrides[$fieldId] = $val;
        }

        return $overrides;
    }

    /** @param array<string, bool> $usedIds */
    public function allocateInstanceId(string $blockType, array &$usedIds): string
    {
        $prefix = str_replace('.', '-', $blockType);
        $prefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix);
        $prefix = is_string($prefix) && $prefix !== '' ? $prefix : 'blk';
        $prefix = substr($prefix, 0, 24);
        do {
            $candidate = $prefix.'-'.bin2hex(random_bytes(4));
        } while (isset($usedIds[$candidate]));
        $usedIds[$candidate] = true;

        return $candidate;
    }

    /**
     * Allocates fresh unique IDs for all nested placements inside a copied placement.
     *
     * @param  array<string, bool>  $usedIds
     * @return array<string, string> oldInstance => newInstance
     */
    public function allocateNestedCopyIds(Placement $source, array &$usedIds): array
    {
        $map = [];
        foreach ($source->slots as $childSlot) {
            foreach ($childSlot->placements as $child) {
                $map[$child->instance] = $this->allocateInstanceId($child->type, $usedIds);
                $map += $this->allocateNestedCopyIds($child, $usedIds);
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $slots
     * @return ?array<string, mixed>
     */
    public static function findFieldSpec(array $slots, string $instance, string $fieldId): ?array
    {
        foreach ($slots as $items) {
            foreach ($items as $item) {
                if (($item['instance'] ?? null) === $instance) {
                    return $item['fields'][$fieldId]['spec'] ?? null;
                }
                $spec = self::findFieldSpec($item['slots'] ?? [], $instance, $fieldId);
                if ($spec !== null) {
                    return $spec;
                }
            }
        }

        return null;
    }
}
