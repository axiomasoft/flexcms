<?php

declare(strict_types=1);

namespace Flex\Search\Integration\CustomFields\Projection\Internal;

use Flex\CustomFields\Query\Contracts\FieldFilter;
use Flex\CustomFields\Schemas\Contracts\FieldCatalogue;
use Flex\CustomFields\Schemas\Contracts\FieldProjectionCatalogue;
use Flex\CustomFields\Types\Enums\FieldOperator;
use Flex\CustomFields\Values\Contracts\FieldValues;
use Flex\CustomFields\Values\Data\RecordSelection;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Enums\FieldUse;
use Flex\Search\Errors\Exceptions\SearchWitnessChanged;
use Flex\Search\Projection\Contracts\ProjectionSnapshotCapabilities;
use Flex\Search\Projection\Contracts\SearchProjectionContributor;
use Flex\Search\Projection\Data\ProjectedValues;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\ProjectionField;
use Flex\Search\Projection\Data\ProjectionFields;
use Flex\Search\Projection\Data\ProjectionSelection;
use Flex\Search\Projection\Enums\FieldType;
use Packman\Attributes\Internal;

#[Internal]
final readonly class FieldProjectionContributor implements ProjectionSnapshotCapabilities, SearchProjectionContributor
{
    public function __construct(private FieldProjectionCatalogue $catalogue, private FieldValues $values, private FieldCatalogue $visibleCatalogue, private FieldFilter $filters) {}

    public function supportsReadOnlySnapshot(): bool
    {
        // The effective schema head may require bootstrap or a shared lock.
        return false;
    }

    public function describe(ProjectionContext $context): ProjectionFields
    {
        $schema = $this->catalogue->snapshot(scope: $context->scope, entity: $context->entity);
        $descriptors = [];
        $operatorWitness = [];
        foreach ($schema->fields as $id => $field) {
            $type = self::type($field->type->value);

            if ($field->localized || $type === null || ! in_array(FieldUse::Read, $field->uses, true)) {
                continue;
            }
            $operators = $field->operators;
            $filter = null;
            $uses = [];
            foreach ($field->uses as $use) {
                if ($use === FieldUse::Filter && $operators !== null) {
                    if (in_array(FieldOperator::Eq, $operators->operators, true) || in_array(FieldOperator::In, $operators->operators, true)) {
                        $filter = new FieldProjectionFilter(catalogue: $this->visibleCatalogue, filter: $this->filters, context: $context, expected: $schema, field: $field->id);
                        $uses[] = $use;
                    }

                    continue;
                }

                if (in_array($use, [FieldUse::Read, FieldUse::Search, FieldUse::Sort, FieldUse::Aggregate], true)
                    && ! ($use === FieldUse::Sort && $field->type->value === 'decimal')) {
                    $uses[] = $use;
                }
            }
            $descriptors[] = new ProjectionField(id: $id, type: $type, uses: $uses, filter: $filter, predicateRequiresRead: true);

            if ($filter !== null && $operators !== null) {
                $names = array_column($operators->operators, 'value');
                sort($names, SORT_STRING);
                $operatorWitness[$id] = $names;
            }
        }
        ksort($operatorWitness, SORT_STRING);

        return new ProjectionFields(fields: $descriptors, revision: hash('sha256', json_encode([
            'corex.search.custom-fields.v1', $schema->revision->value, $schema->mappingDigest, $operatorWitness,
        ], JSON_THROW_ON_ERROR)));
    }

    public function project(ProjectionContext $context, RecordRef $record, ProjectionSelection $selection): ProjectedValues
    {
        if ($record->entity !== $context->entity->value) {
            throw SearchWitnessChanged::changed();
        }

        $schema = $this->catalogue->snapshot(scope: $context->scope, entity: $context->entity);
        $selected = [];
        foreach ($selection->fields as $id) {
            $field = $schema->fields[$id] ?? null;

            if ($field !== null && ! $field->localized && self::type($field->type->value) !== null && in_array(FieldUse::Read, $field->uses, true)) {
                $selected[] = $id;
            }
        }

        if ($selected === []) {
            return new ProjectedValues([]);
        }

        $snapshot = $this->values->readMany(scope: $context->scope, records: new RecordSelection([$record]), selection: new FieldSelection($selected))->items[0] ?? null;

        if ($snapshot === null) {
            return new ProjectedValues([]);
        }

        if ($snapshot->record->entity !== $record->entity || $snapshot->record->id !== $record->id || $snapshot->schemaRevision->value !== $schema->revision->value) {
            throw SearchWitnessChanged::changed();
        }

        $values = [];
        foreach ($snapshot->values as $id => $value) {
            $decoded = json_decode($value->document->canonicalJson, flags: JSON_THROW_ON_ERROR);

            if (! in_array($id, $selected, true) || (! is_string($decoded) && ! is_bool($decoded) && ! is_int($decoded) && $decoded !== null)) {
                throw SearchWitnessChanged::changed();
            }
            $values[$id] = $decoded;
        }

        return new ProjectedValues($values);
    }

    private static function type(string $type): ?FieldType
    {
        return match ($type) {
            'text', 'decimal', 'date', 'datetime', 'select', 'url', 'email', 'phone' => FieldType::Text,
            'int' => FieldType::Integer,
            'bool' => FieldType::Boolean,
            default => null,
        };
    }
}
