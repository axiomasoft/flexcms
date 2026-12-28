<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Exceptions\ContentException;

/** Three-way comparison of sparse, mapper-produced edits. Never diff an old form against the winner. */
final class DraftConflict
{
    /** @return list<array<string, mixed>> */
    public static function changes(FormState $base, DraftPatch $intent): array
    {
        $changes = [];
        foreach ($intent->operations as $op) {
            if ($op['op'] === 'set_page_metadata') {
                foreach (['parentId', 'slug'] as $field) {
                    if (array_key_exists($field, $op)) {
                        $changes[] = ['op' => 'set_page_metadata', $field => $op[$field]];
                    }
                }
                foreach ($op['seo'] ?? [] as $key => $value) {
                    $changes[] = ['op' => 'set_page_metadata', 'seo' => [$key => $value]];
                }
            } elseif (in_array($op['op'], ['set_field', 'reset_field', 'set_variant', 'set_section_field'], true)
                && ($op['op'] !== 'set_section_field' || $op['fieldId'] !== 'preset')) {
                $changes[] = $op;
            } else {
                // Never partially replay a move, copy, deletion or section rebinding as field edits.
                throw new ContentException('structure_changed', 409, 'Изменение структуры требует повторного редактирования.');
            }
        }

        $rows = [];
        foreach ($changes as $op) {
            $fieldId = self::fieldId($op);
            $instance = $op['instance'] ?? $base->nodeId;
            $mine = match ($op['op']) {
                'set_page_metadata' => isset($op['seo']) ? $op['seo'][$fieldId] : $op[$fieldId],
                'set_variant' => $op['variant'],
                'reset_field' => null,
                default => $op['value'],
            };
            $row = ['instance' => $instance, 'fieldId' => $fieldId, 'op' => $op, 'mine' => $mine];
            $rows[] = $row + ['base' => self::read($base, $row)];
        }

        return $rows;
    }

    /**
     * Each operation in the review represents exactly one field.
     *
     * @param  array<string, mixed>  $op
     */
    public static function fieldId(array $op): string
    {
        return match ($op['op'] ?? '') {
            'set_page_metadata' => match (true) {
                array_key_exists('parentId', $op) => 'parentId',
                isset($op['slug']) => 'slug',
                default => is_array($op['seo'] ?? null) && $op['seo'] !== [] ? (string) array_key_first($op['seo']) : '',
            },
            'set_variant' => 'variant',
            default => is_string($op['fieldId'] ?? null) ? $op['fieldId'] : '',
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{value: mixed, mode: string, binding?: list<mixed>}
     */
    public static function read(FormState $form, array $row): array
    {
        $field = is_string($row['fieldId'] ?? null) ? $row['fieldId'] : '';
        $op = is_array($row['op'] ?? null) ? $row['op'] : [];
        $kind = is_string($op['op'] ?? null) ? $op['op'] : '';
        if ($kind === 'set_page_metadata') {
            $value = match ($field) {
                'parentId' => $form->parentId,
                'slug' => $form->slug,
                default => $form->seo[$field] ?? null,
            };

            return ['value' => $value, 'mode' => 'metadata'];
        }
        if ($kind === 'set_section_field') {
            if (! array_key_exists($field, $form->sectionValues)) {
                throw new ContentException('field_unavailable', 409, 'Поле секции больше недоступно.');
            }

            return ['value' => $form->sectionValues[$field], 'mode' => 'section'];
        }

        $instance = is_string($row['instance'] ?? null) ? $row['instance'] : '';
        $item = self::placement($form->slots, $instance);
        if ($item === null) {
            throw new ContentException('field_unavailable', 409, 'Блок больше недоступен.');
        }
        $binding = [$item['type'] ?? null, $item['schemaVersion'] ?? null, $item['preset'] ?? null];
        if ($kind === 'set_variant') {
            return ['value' => $item['variant'] ?? null, 'mode' => 'variant', 'binding' => $binding];
        }
        $fields = is_array($item['fields'] ?? null) ? $item['fields'] : [];
        $entry = is_array($fields[$field] ?? null) ? $fields[$field] : null;
        $origin = is_array($entry['origin'] ?? null) ? $entry['origin'] : [];
        $spec = is_array($entry['spec'] ?? null) ? $entry['spec'] : [];
        $allowedLayers = is_array($spec['allowedLayers'] ?? null) ? $spec['allowedLayers'] : ['local'];
        if ($entry === null || ($origin['locked'] ?? false) === true || ! in_array('local', $allowedLayers, true)) {
            throw new ContentException('field_unavailable', 403, 'Поле больше недоступно.');
        }

        return [
            'value' => $entry['value'] ?? null,
            'mode' => is_string($entry['mode'] ?? null) ? $entry['mode'] : 'inherit',
            'binding' => $binding,
        ];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $slots
     * @return ?array<string, mixed>
     */
    private static function placement(array $slots, string $instance): ?array
    {
        foreach ($slots as $items) {
            foreach ($items as $item) {
                if (($item['instance'] ?? null) === $instance) {
                    return $item;
                }
                $childSlots = is_array($item['slots'] ?? null) ? $item['slots'] : [];
                /** @var array<string, list<array<string, mixed>>> $childSlots */
                if (($child = self::placement($childSlots, $instance)) !== null) {
                    return $child;
                }
            }
        }

        return null;
    }
}
