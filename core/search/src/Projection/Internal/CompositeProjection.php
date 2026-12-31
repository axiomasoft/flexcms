<?php

declare(strict_types=1);

namespace Flex\Search\Projection\Internal;

use Flex\Foundation\Data\Data\RecordRef;
use Flex\Search\Errors\Exceptions\SearchWitnessChanged;
use Flex\Search\Projection\Contracts\BatchSearchProjectionContributor;
use Flex\Search\Projection\Contracts\ProjectionSnapshotCapabilities;
use Flex\Search\Projection\Contracts\SearchProjectionContributor;
use Flex\Search\Projection\Data\ProjectedValues;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\ProjectionFields;
use Flex\Search\Projection\Data\ProjectionSelection;
use Flex\Search\Projection\Data\RecordRefs;
use Packman\Attributes\Internal;

#[Internal]
final readonly class CompositeProjection implements BatchSearchProjectionContributor, ProjectionSnapshotCapabilities
{
    /** @param iterable<SearchProjectionContributor> $contributors */
    public function __construct(private iterable $contributors) {}

    public function supportsReadOnlySnapshot(): bool
    {
        foreach ($this->contributors as $contributor) {
            if ($contributor instanceof ProjectionSnapshotCapabilities && ! $contributor->supportsReadOnlySnapshot()) {
                return false;
            }
        }

        return true;
    }

    public function describe(ProjectionContext $context): ProjectionFields
    {
        $fields = [];
        $revisions = [];
        foreach ($this->contributors as $contributor) {
            $schema = $contributor->describe($context);
            $revisions[] = $schema->revision;
            array_push($fields, ...$schema->fields);
        }

        usort($fields, static fn ($a, $b): int => strcmp($a->id, $b->id));
        sort($revisions, SORT_STRING);
        $mapping = [];
        foreach ($fields as $field) {
            $uses = array_column($field->uses, 'value');
            sort($uses, SORT_STRING);
            $shape = [$field->id, $field->type->value, $uses];

            if ($field->physicalId !== null || $field->authorizationField !== null || $field->predicateRequiresRead) {
                $shape[] = [$field->physicalId, $field->authorizationField, $field->predicateRequiresRead];
            }
            $mapping[] = $shape;
        }

        return new ProjectionFields(fields: $fields, revision: hash('sha256', json_encode([1, $context->entity->value, $revisions, $mapping], JSON_THROW_ON_ERROR)));
    }

    public function project(ProjectionContext $context, RecordRef $record, ProjectionSelection $selection): ProjectedValues
    {
        return $this->projectMany($context, new RecordRefs([$record]), $selection)[$record->id] ?? new ProjectedValues([]);
    }

    public function projectMany(ProjectionContext $context, RecordRefs $records, ProjectionSelection $selection): array
    {
        if ($records->records === [] || $selection->fields === []) {
            return [];
        }

        /** @var array<string, RecordRef> $recordMap */
        $recordMap = [];
        /** @var array<string, array<string, string|int|bool|null>> $valuesById */
        $valuesById = [];
        foreach ($records->records as $ref) {
            if (isset($recordMap[$ref->id])) {
                throw SearchWitnessChanged::changed();
            }
            $recordMap[$ref->id] = $ref;
            $valuesById[$ref->id] = [];
        }

        foreach ($this->contributors as $contributor) {
            $owned = array_column($contributor->describe($context)->fields, 'id');
            $fields = array_values(array_intersect($selection->fields, $owned));

            if ($fields === []) {
                continue;
            }
            $subSelection = new ProjectionSelection($fields);

            if ($contributor instanceof BatchSearchProjectionContributor) {
                $parts = $contributor->projectMany($context, $records, $subSelection);
                foreach ($parts as $id => $part) {
                    if (! isset($recordMap[$id])) {
                        throw SearchWitnessChanged::changed();
                    }
                    if (array_diff(array_keys($part->values), $fields) !== [] || array_intersect_key($part->values, $valuesById[$id]) !== []) {
                        throw SearchWitnessChanged::changed();
                    }
                    $valuesById[$id] += $part->values;
                }

                continue;
            }

            foreach ($records->records as $ref) {
                $part = $contributor->project($context, $ref, $subSelection);
                if (array_diff(array_keys($part->values), $fields) !== [] || array_intersect_key($part->values, $valuesById[$ref->id]) !== []) {
                    throw SearchWitnessChanged::changed();
                }
                $valuesById[$ref->id] += $part->values;
            }
        }

        $projected = [];
        foreach ($valuesById as $id => $vals) {
            $projected[$id] = new ProjectedValues($vals);
        }

        return $projected;
    }
}
