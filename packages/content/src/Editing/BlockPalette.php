<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Render\Data\BlockRegistry;

/** The compiled release is the only source of enabled block and field types. */
final readonly class BlockPalette
{
    public function __construct(private BlockRegistry $registry) {}

    /** @return array<string, array<string, mixed>> */
    public function forSlot(string $slot): array
    {
        return array_filter($this->registry->editorSchema()['blocks'],
            static fn (array $schema): bool => in_array($slot, $schema['allowedSlots'], true));
    }

    /** @return array<string, mixed> */
    public function schema(string $type, string $slot): array
    {
        $schema = $this->forSlot($slot)[$type] ?? null;
        if ($schema === null) {
            throw new ContentException('forbidden_block', 422, 'Block is not enabled in this slot.');
        }

        return $schema;
    }

    /** @param array<string, mixed> $schema @param array<string, mixed> $values */
    public function compatible(array $schema, array $values): bool
    {
        $matches = false;
        foreach ($schema['fields'] as $field => $spec) {
            if (array_key_exists($field, $values)) {
                if (! in_array('shared', $spec['allowedLayers'] ?? ['shared'], true) || ! FieldSchemaValidator::accepts($spec, $values[$field])) {
                    return false;
                }
                $matches = true;
            } elseif (($spec['required'] ?? false) && ! array_key_exists('default', $spec)) {
                return false;
            }
        }

        return $matches;
    }

    /** @param array<string, mixed> $schema @param array<string, mixed> $shared @return array<string, mixed> */
    public function fields(array $schema, array $shared = []): array
    {
        $fields = [];
        foreach ($schema['fields'] as $id => $spec) {
            $value = array_key_exists($id, $shared) ? $shared[$id] : ($spec['default'] ?? null);
            $fields[$id] = ['mode' => 'inherit', 'value' => $value, 'dirty' => false,
                'origin' => ['source' => array_key_exists($id, $shared) ? 'shared' : 'schema', 'locked' => false],
                'spec' => $spec];
        }

        return $fields;
    }
}
