<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Preview\BlockPreviewRegistry;

/**
 * Maps server DraftDocument slots recursively into sparse Filament Builder FormState arrays,
 * preserving field origin ladders without materializing inherited defaults.
 */
final class SlotFormMapper
{
    /**
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     */
    public function __construct(
        private readonly FieldValueNormalizer $normalizer,
        private readonly ResolveField $resolveField,
        private readonly array $themeDefaultsByBlock = [],
        private readonly ?BlockPreviewRegistry $previewRegistry = null,
    ) {}

    /**
     * @param  array<string, list<string>>  $visibleFieldsByBlock
     * @param  array<string, bool>  $hiddenSet
     * @param  array<string, array<string, mixed>>  $sections
     * @param  array<string, array<string, mixed>>  $locked
     * @param  array<string, array<string, mixed>>  $previewSections
     * @param  array<string, array<string, mixed>>  $pickupSnapshots
     * @return list<array<string, mixed>>
     */
    public function mapSlotToForm(
        Slot $slot,
        array $visibleFieldsByBlock,
        array $hiddenSet,
        array $sections,
        array $locked,
        array $previewSections,
        ?object $snapshot,
        array &$pickupSnapshots,
    ): array {
        $items = [];
        foreach ($slot->placements as $placement) {
            if (isset($hiddenSet[$placement->instance])) {
                continue;
            }
            $schema = $this->normalizer->blockSchema($placement->type);
            $allFields = (array) ($schema['fields'] ?? []);
            $visibleList = $visibleFieldsByBlock[$placement->type] ?? array_keys($allFields);

            $sharedValues = [];
            $previewSharedValues = [];
            if ($placement->preset !== null) {
                if (isset($sections[$placement->preset])) {
                    $sec = $sections[$placement->preset];
                    $sharedValues = is_array($sec['values'] ?? null) ? $sec['values'] : $sec;
                }
                if (isset($previewSections[$placement->preset])) {
                    $psec = $previewSections[$placement->preset];
                    $previewSharedValues = is_array($psec['values'] ?? null) ? $psec['values'] : $psec;
                }
            }
            $themeDefaults = $this->themeDefaultsByBlock[$placement->type] ?? [];
            $lockedFields = $locked[$placement->instance] ?? [];

            $mappedFields = [];
            foreach ($visibleList as $fieldId) {
                if (! array_key_exists($fieldId, $allFields)) {
                    continue;
                }
                $fieldId = (string) $fieldId;
                /** @var array<string, mixed> $fieldSpec */
                $fieldSpec = (array) $allFields[$fieldId];
                $schemaDefault = array_key_exists('default', $fieldSpec) ? [$fieldId => $fieldSpec['default']] : [];
                /** @var array<string, array<string, mixed>> $layers */
                $layers = [
                    'locked' => $lockedFields,
                    'local' => $placement->overrides,
                    'shared' => $sharedValues,
                    'call' => [],
                    'theme' => $themeDefaults,
                    'schema' => $schemaDefault,
                ];
                $allowedLayers = is_array($fieldSpec['allowedLayers'] ?? null) ? $fieldSpec['allowedLayers'] : array_keys($layers);
                $layers = array_intersect_key($layers, array_fill_keys($allowedLayers, true));
                /** @var array<string, mixed> $previewSharedValues */
                $origin = $this->resolveField->explain(
                    $fieldId,
                    $layers,
                    static fn (mixed $v): bool => FieldSchemaValidator::accepts($fieldSpec, $v),
                    $previewSharedValues,
                );

                $hasLocal = array_key_exists($fieldId, $placement->overrides);
                $mode = 'inherit';
                if ($hasLocal) {
                    $mode = $placement->overrides[$fieldId] === null ? 'explicit_null' : 'local';
                }

                $mappedFields[$fieldId] = [
                    'mode' => $mode,
                    'value' => $origin->value,
                    'dirty' => false,
                    'origin' => $origin->toArray(),
                    'spec' => $fieldSpec,
                ];
            }

            if ($snapshot !== null) {
                $previewRegistry = $this->previewRegistry;
                if (! $previewRegistry instanceof BlockPreviewRegistry && function_exists('app') && app()->bound(BlockPreviewRegistry::class)) {
                    $previewRegistry = app(BlockPreviewRegistry::class);
                }
                $described = $previewRegistry?->for($placement->type)?->describeSnapshot($snapshot);
                if ($described !== null) {
                    $pickupSnapshots[$placement->instance] = $described;
                }
            }

            $nestedFormSlots = [];
            foreach ($placement->slots as $childSlotName => $childSlot) {
                $nestedFormSlots[$childSlotName] = $this->mapSlotToForm(
                    slot: $childSlot,
                    visibleFieldsByBlock: $visibleFieldsByBlock,
                    hiddenSet: $hiddenSet,
                    sections: $sections,
                    locked: $locked,
                    previewSections: $previewSections,
                    snapshot: $snapshot,
                    pickupSnapshots: $pickupSnapshots,
                );
            }

            $sectionVersion = null;
            if ($placement->preset !== null && isset($sections[$placement->preset])) {
                $secMeta = $sections[$placement->preset];
                $sectionVersion = $secMeta['revision'] ?? ($secMeta['version'] ?? null);
            }

            $items[] = [
                'action' => 'keep',
                'instance' => $placement->instance,
                'type' => $placement->type,
                'schemaVersion' => $placement->schemaVersion,
                'variant' => $placement->variant,
                'preset' => $placement->preset,
                'sectionVersion' => $sectionVersion,
                'origin' => $placement->origin,
                'fields' => $mappedFields,
                'slots' => $nestedFormSlots,
            ];
        }

        return $items;
    }
}
