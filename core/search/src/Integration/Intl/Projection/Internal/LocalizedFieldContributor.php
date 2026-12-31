<?php

declare(strict_types=1);

namespace Flex\Search\Integration\Intl\Projection\Internal;

use Flex\Foundation\Data\Data\RecordRef;
use Flex\Intl\Locale\Contracts\LocaleValidation;
use Flex\Intl\Locale\Data\LocaleResolution;
use Flex\Intl\Translation\Data\LocalizedText;
use Flex\Search\Integration\Intl\Contracts\BatchLocalizedSearchValues;
use Flex\Search\Integration\Intl\Contracts\LocalizedSearchValues;
use Flex\Search\Integration\Intl\Projection\Data\LocalizedFieldBinding;
use Flex\Search\Projection\Contracts\BatchSearchProjectionContributor;
use Flex\Search\Projection\Data\ProjectedValues;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\ProjectionField;
use Flex\Search\Projection\Data\ProjectionFields;
use Flex\Search\Projection\Data\ProjectionSelection;
use Flex\Search\Projection\Data\RecordRefs;
use Flex\Search\Projection\Enums\FieldType;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LocalizedFieldContributor implements BatchSearchProjectionContributor
{
    public function __construct(
        private LocalizedFieldProjector $projector,
        private LocaleValidation $locales,
        private ?LocalizedSearchValues $source,
    ) {}

    public function describe(ProjectionContext $context): ProjectionFields
    {
        $shapes = $this->shapes($context);
        $fields = [];
        $metadata = [];

        foreach ($shapes as $id => [$binding, $locale, $physical]) {
            $fields[] = new ProjectionField(
                id: $id, type: FieldType::Text, uses: $binding->uses,
                physicalId: $physical, authorizationField: $binding->fieldId, predicateRequiresRead: true,
            );
            $uses = array_column($binding->uses, 'value');
            sort($uses, SORT_STRING);
            $metadata[$id] = [
                $binding->fieldId, $locale->used, $physical, $binding->declaredField, $binding->schemaHash, $uses,
                $locale->fallbackChain, $locale->policyHash, $locale->icuVersion,
            ];
        }

        return new ProjectionFields(fields: $fields, revision: hash('sha256', json_encode(['corex.search-intl.projection.v1', $metadata], JSON_THROW_ON_ERROR)));
    }

    public function project(ProjectionContext $context, RecordRef $record, ProjectionSelection $selection): ProjectedValues
    {
        return $this->projectMany($context, new RecordRefs([$record]), $selection)[$record->id] ?? new ProjectedValues([]);
    }

    public function projectMany(ProjectionContext $context, RecordRefs $records, ProjectionSelection $selection): array
    {
        if ($this->source === null || $records->records === [] || $selection->fields === []) {
            return [];
        }

        $matching = array_values(array_filter(
            $records->records,
            static fn (RecordRef $ref): bool => $ref->entity === $context->entity->value,
        ));
        if ($matching === []) {
            return [];
        }

        $activeShapes = [];
        /** @var array<string, LocalizedFieldBinding> $bindingsByFieldId */
        $bindingsByFieldId = [];
        foreach ($this->shapes($context) as $id => [$binding, $locale]) {
            if (! in_array($id, $selection->fields, true)) {
                continue;
            }
            $activeShapes[$id] = [$binding, $locale];
            $bindingsByFieldId[$binding->fieldId] ??= $binding;
        }

        if ($activeShapes === []) {
            return [];
        }

        $matchingRefs = new RecordRefs($matching);
        /** @var array<string, array<string, LocalizedText|null>> $textsByField */
        $textsByField = [];
        foreach ($bindingsByFieldId as $fieldId => $binding) {
            if ($this->source instanceof BatchLocalizedSearchValues) {
                $textsByField[$fieldId] = $this->source->loadMany(context: $context, field: $binding, records: $matchingRefs);

                continue;
            }
            $perRecord = [];
            foreach ($matching as $ref) {
                $perRecord[$ref->id] = $this->source->load(context: $context, field: $binding, record: $ref);
            }
            $textsByField[$fieldId] = $perRecord;
        }

        $results = [];
        foreach ($matching as $ref) {
            $values = [];
            foreach ($activeShapes as $id => [$binding, $locale]) {
                $text = $textsByField[$binding->fieldId][$ref->id] ?? null;

                if ($text !== null && $text->declaredField === $binding->declaredField && $text->schemaHash === $binding->schemaHash) {
                    $value = $this->projector->project(text: $text, locale: $locale);

                    if ($value !== null) {
                        $values[$id] = $value;
                    }
                }
            }
            $results[$ref->id] = new ProjectedValues($values);
        }

        return $results;
    }

    /** @return array<string, array{LocalizedFieldBinding, LocaleResolution, string}> */
    private function shapes(ProjectionContext $context): array
    {
        if ($this->source === null) {
            return [];
        }
        $locales = $this->source->locales($context);
        foreach ($locales as $locale) {
            if ($this->locales->validate($locale->used) !== $locale->used) {
                throw new InvalidArgumentException('A localized Search shape requires a canonical supported locale.');
            }
        }
        $shapes = [];
        $physicalKeys = [];
        foreach ($this->source->fields($context) as $binding) {
            foreach ($locales as $locale) {
                $id = $binding->shapeId($locale->used);
                $tuple = ['corex.search-intl.field.v1', $binding->fieldId, $locale->used];
                $physical = 'l_'.substr(hash('sha256', json_encode($tuple, JSON_THROW_ON_ERROR)), 0, 60);

                if (isset($shapes[$id]) || isset($physicalKeys[$physical])) {
                    throw new InvalidArgumentException('Localized Search field mapping contains a duplicate shape or physical key.');
                }
                $shapes[$id] = [$binding, $locale, $physical];
                $physicalKeys[$physical] = true;
            }
        }
        ksort($shapes, SORT_STRING);

        return $shapes;
    }
}
