<?php

declare(strict_types=1);

namespace Flex\Search\Query\Internal;

use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Enums\FieldUse;
use Flex\Search\Errors\Exceptions\SearchWitnessChanged;
use Flex\Search\Projection\Contracts\BatchSearchProjectionContributor;
use Flex\Search\Projection\Contracts\SearchProjectionContributor;
use Flex\Search\Projection\Contracts\SearchSource;
use Flex\Search\Projection\Data\ProjectedValues;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\ProjectionSelection;
use Flex\Search\Projection\Data\RecordRefs;
use Flex\Search\Query\Data\Candidate;
use Flex\Search\Query\Data\SearchHit;
use Flex\Search\Query\Data\SearchQuery;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizedHydrator
{
    public function __construct(
        private SearchSource $source,
        private SearchProjectionContributor $projection,
        private DataScopeAuthorizer $authorization,
    ) {}

    /** @param list<Candidate> $candidates */
    public function hydrate(ProjectionContext $context, SearchPlan $plan, SearchQuery $query, array $candidates): LoadedHits
    {
        $allowed = [];
        foreach ($candidates as $candidate) {
            $ref = $candidate->record;
            foreach ($plan->operations as $request) {
                if (! $this->authorization->authorize(scope: $context->scope, record: $ref, fields: $request->fields, use: $request->use)->allowed) {
                    continue 2;
                }
            }
            $allowed[$ref->id] = $candidate;
        }

        if ($allowed === []) {
            return new LoadedHits(hits: [], revisions: [], candidates: []);
        }

        $rows = [];
        foreach ($this->source->load(scope: $context->scope, records: new RecordRefs(array_column($allowed, 'record')))->records as $row) {
            $id = $row->record->id;

            if (! isset($allowed[$id]) || $allowed[$id]->record->entity !== $row->record->entity || isset($rows[$id])) {
                throw SearchWitnessChanged::changed();
            }
            $rows[$id] = $row;
        }

        $hits = [];
        $revisions = [];
        $confirmed = [];
        $textMapping = [];
        foreach ($query->searchFields as $field) {
            $textMapping[$field] = $plan->fields[$field]->physicalId ?? $field;
        }
        $textFields = new ProjectionSelection(array_values($textMapping));
        $active = [];
        $batchRefs = [];
        /** @var array<string, true> $unionSelectedMap */
        $unionSelectedMap = [];
        foreach ($allowed as $id => $candidate) {
            $ref = $candidate->record;
            $row = $rows[$id] ?? null;

            if ($row === null) {
                continue;
            }

            $read = [];
            foreach ($query->fields as $field) {
                $underlying = $plan->fields[$field]->authorizationField;

                if ($plan->mayRead(field: $field, id: $ref->id)
                    && $this->authorization->authorize(scope: $context->scope, record: $ref, fields: new FieldSelection([$field]), use: FieldUse::Read)->allowed
                    && ($underlying === null || $this->authorization->authorize(scope: $context->scope, record: $ref, fields: new FieldSelection([$underlying]), use: FieldUse::Read)->allowed)) {
                    $read[] = $field;
                }
            }
            $selected = array_values(array_unique([...$read, ...$query->searchFields, ...array_column($plan->filters, 'field')]));
            $active[$id] = ['candidate' => $candidate, 'row' => $row, 'read' => $read, 'selected' => $selected];
            if ($selected !== []) {
                $batchRefs[] = $ref;
                foreach ($selected as $field) {
                    $unionSelectedMap[$field] = true;
                }
            }
        }

        $unionSelected = array_keys($unionSelectedMap);
        $batchedProjections = null;
        if ($batchRefs !== [] && $this->projection instanceof BatchSearchProjectionContributor) {
            $batchedProjections = $this->projection->projectMany(
                context: $context,
                records: new RecordRefs($batchRefs),
                selection: new ProjectionSelection($unionSelected),
            );
        }

        foreach ($active as $id => $entry) {
            $candidate = $entry['candidate'];
            $ref = $candidate->record;
            $row = $entry['row'];
            $read = $entry['read'];
            $selected = $entry['selected'];
            $values = array_intersect_key($row->values->values, array_flip($selected));

            if ($selected !== []) {
                if ($batchedProjections !== null) {
                    $part = $batchedProjections[$id] ?? new ProjectedValues([]);
                    foreach ($part->values as $field => $value) {
                        if (! isset($unionSelectedMap[$field])) {
                            throw SearchWitnessChanged::changed();
                        }
                        if (! in_array($field, $selected, true)) {
                            continue;
                        }
                        if (array_key_exists($field, $values) && $values[$field] !== $value) {
                            throw SearchWitnessChanged::changed();
                        }
                        $values[$field] = $value;
                    }
                } else {
                    $part = $this->projection->project(context: $context, record: $ref, selection: new ProjectionSelection($selected));
                    foreach ($part->values as $field => $value) {
                        if (! in_array($field, $selected, true) || (array_key_exists($field, $values) && $values[$field] !== $value)) {
                            throw SearchWitnessChanged::changed();
                        }
                        $values[$field] = $value;
                    }
                }
            }

            foreach ($values as $field => $value) {
                if (! $plan->fields[$field]->type->accepts($value)) {
                    throw SearchWitnessChanged::changed();
                }
            }

            if ($query->text !== null) {
                $physicalText = [];
                foreach ($textMapping as $field => $physical) {
                    if (array_key_exists($field, $values)) {
                        $physicalText[$physical] = $values[$field];
                    }
                }

                if ($candidate->textWitnesses?->matches(new ProjectedValues($physicalText), $textFields) !== true) {
                    continue;
                }
            }
            foreach ($plan->filters as $filter) {
                if (! array_key_exists($filter->field, $values) || ! in_array($values[$filter->field], $filter->values, true)) {
                    continue 2;
                }
            }
            $confirmed[] = $candidate;
            $hits[] = new SearchHit(record: $ref, projection: new ProjectedValues(array_intersect_key($values, array_flip($read))));
            $revisions[$ref->id] = $row->revision;
        }

        return new LoadedHits(hits: $hits, revisions: $revisions, candidates: $confirmed);
    }
}
