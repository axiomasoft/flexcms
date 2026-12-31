<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Search;

use Flex\CustomFields\Query\Contracts\FieldFilter;
use Flex\CustomFields\Schemas\Contracts\FieldCatalogue;
use Flex\CustomFields\Schemas\Contracts\FieldProjectionCatalogue;
use Flex\CustomFields\Schemas\Data\FieldId;
use Flex\CustomFields\Schemas\Data\FieldProjectionSchema;
use Flex\CustomFields\Schemas\Data\FieldProjectionShape;
use Flex\CustomFields\Schemas\Data\SchemaRevision;
use Flex\CustomFields\Types\Data\FieldTypeId;
use Flex\CustomFields\Types\Data\FieldValue;
use Flex\CustomFields\Values\Contracts\FieldValues;
use Flex\CustomFields\Values\Data\DocumentRevision;
use Flex\CustomFields\Values\Data\FieldPatch;
use Flex\CustomFields\Values\Data\FieldValueBatch;
use Flex\CustomFields\Values\Data\FieldValueSnapshot;
use Flex\CustomFields\Values\Data\FieldWriteReceipt;
use Flex\CustomFields\Values\Data\RecordSelection;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Contracts\FieldUsePolicy;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\DataScopeAccessDecision;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\FieldUsePlan;
use Flex\Foundation\Data\Data\FieldUseRequest;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Data\WriteToken;
use Flex\Foundation\Data\Enums\FieldUse;
use Flex\Intl\Locale\Contracts\LocaleValidation;
use Flex\Intl\Locale\Data\LocaleResolution;
use Flex\Intl\Translation\Contracts\TranslationReader;
use Flex\Intl\Translation\Data\LocalizedText;
use Flex\Intl\Translation\Data\TranslationResult;
use Flex\Search\Index\Data\IndexTarget;
use Flex\Search\Integration\CustomFields\Projection\Internal\FieldProjectionContributor;
use Flex\Search\Integration\Intl\Contracts\BatchLocalizedSearchValues;
use Flex\Search\Integration\Intl\Projection\Data\LocalizedFieldBinding;
use Flex\Search\Integration\Intl\Projection\Internal\LocalizedFieldContributor;
use Flex\Search\Integration\Intl\Projection\Internal\LocalizedFieldProjector;
use Flex\Search\Internal\Postgres\SearchTextExpression;
use Flex\Search\Projection\Contracts\SearchSource;
use Flex\Search\Projection\Data\ProjectedValues;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\RecordBatch;
use Flex\Search\Projection\Data\RecordRefs;
use Flex\Search\Projection\Data\SourceRecord;
use Flex\Search\Projection\Data\SourceRecords;
use Flex\Search\Projection\Internal\CompositeProjection;
use Flex\Search\Query\Data\Candidate;
use Flex\Search\Query\Data\SearchQuery;
use Flex\Search\Query\Internal\AuthorizedHydrator;
use Flex\Search\Query\Internal\SearchPlan;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use PHPUnit\Framework\TestCase;

final class SearchBatchHydrationAndSqlTest extends TestCase
{
    public function test_search_text_expression_uses_immutable_concatenation(): void
    {
        $expr = new SearchTextExpression(['title', 'body'], 'simple');
        $conn = self::createStub(Connection::class);
        $sql = $expr->getValue(new PostgresGrammar($conn));

        self::assertSame(
            "to_tsvector('simple'::regconfig, COALESCE(\"title\", '') || ' ' || COALESCE(\"body\", '')) @@ websearch_to_tsquery(?::regconfig, ?)",
            $sql,
        );
        self::assertStringNotContainsString('concat_ws', $sql);
    }

    public function test_authorized_hydrator_batches_custom_fields_and_localized_projections_and_keeps_per_record_authz(): void
    {
        $scope = new DataScope(
            deploymentId: 'default',
            accountId: '01950000-0000-7000-8000-000000000010',
            workspaceId: '01950000-0000-7000-8000-0000000000a1',
            bindingId: 'default',
            bindingGeneration: 1,
            accountIncarnation: 'default',
            restoreEpoch: str_repeat('a', 64),
            principalKind: 'user',
            principalId: 'usr-1',
        );
        $entity = new EntityHandle('article');
        $context = new ProjectionContext(scope: $scope, entity: $entity);

        $cfFieldId = '01950000-0000-7000-8000-000000000111';
        $revision = new SchemaRevision(str_repeat('1', 64));
        $schema = new FieldProjectionSchema(
            revision: $revision,
            mappingDigest: str_repeat('2', 64),
            fields: [
                $cfFieldId => new FieldProjectionShape(
                    id: new FieldId($cfFieldId),
                    type: new FieldTypeId('text'),
                    uses: [FieldUse::Read],
                    operators: null,
                    localized: false,
                ),
            ],
        );

        $snapshotCalls = 0;
        $readManyCalls = 0;
        $loadManyCalls = 0;

        $catalogue = new class($schema, $snapshotCalls) implements FieldProjectionCatalogue
        {
            public function __construct(
                private readonly FieldProjectionSchema $schema,
                private int &$calls,
            ) {}

            public function snapshot(DataScope $scope, EntityHandle $entity): FieldProjectionSchema
            {
                $this->calls++;

                return $this->schema;
            }
        };

        $fieldValues = new class($revision, $cfFieldId, $readManyCalls) implements FieldValues
        {
            public function __construct(
                private readonly SchemaRevision $revision,
                private readonly string $fieldId,
                private int &$calls,
            ) {}

            public function read(DataScope $scope, RecordRef $record, FieldSelection $selection): FieldValueSnapshot
            {
                throw new \RuntimeException('Single read() must not be called.');
            }

            public function readMany(DataScope $scope, RecordSelection $records, FieldSelection $selection): FieldValueBatch
            {
                $this->calls++;
                $items = [];
                foreach ($records->records as $ref) {
                    $items[] = new FieldValueSnapshot(
                        record: $ref,
                        schemaRevision: $this->revision,
                        valueRevision: new DocumentRevision(str_repeat('3', 64)),
                        values: [$this->fieldId => FieldValue::from('cf-'.$ref->id)],
                    );
                }

                return new FieldValueBatch(items: $items, rejections: []);
            }

            public function update(DataScope $scope, RecordRef $record, FieldPatch $patch, WriteToken $token): FieldWriteReceipt
            {
                throw new \RuntimeException('Unused.');
            }
        };

        $cfContributor = new FieldProjectionContributor(
            catalogue: $catalogue,
            values: $fieldValues,
            visibleCatalogue: self::createStub(FieldCatalogue::class),
            filters: self::createStub(FieldFilter::class),
        );

        $locale = new LocaleResolution(
            requested: 'en',
            used: 'en',
            origin: 'test',
            fallbackChain: ['en'],
            wasFallback: false,
            policyHash: str_repeat('4', 64),
            icuVersion: null,
        );
        $binding = new LocalizedFieldBinding(
            fieldId: 'headline',
            declaredField: 'headline',
            schemaHash: str_repeat('5', 64),
            uses: [FieldUse::Read],
        );
        $intlFieldId = $binding->shapeId('en');

        $intlSource = new class($locale, $binding, $loadManyCalls) implements BatchLocalizedSearchValues
        {
            public function __construct(
                private readonly LocaleResolution $locale,
                private readonly LocalizedFieldBinding $binding,
                private int &$calls,
            ) {}

            public function locales(ProjectionContext $context): array
            {
                return [$this->locale];
            }

            public function fields(ProjectionContext $context): array
            {
                return [$this->binding];
            }

            public function load(ProjectionContext $context, LocalizedFieldBinding $field, RecordRef $record): ?LocalizedText
            {
                throw new \RuntimeException('Single load() must not be called.');
            }

            public function loadMany(ProjectionContext $context, LocalizedFieldBinding $field, RecordRefs $records): array
            {
                $this->calls++;
                $out = [];
                foreach ($records->records as $ref) {
                    $out[$ref->id] = new LocalizedText(
                        declaredField: $field->declaredField,
                        schemaHash: $field->schemaHash,
                        map: ['en' => 'loc-'.$ref->id],
                    );
                }

                return $out;
            }
        };

        $localeValidator = new class implements LocaleValidation
        {
            public function validate(string $tag): string
            {
                return $tag;
            }
        };
        $translationReader = new class implements TranslationReader
        {
            public function read(LocalizedText $text, LocaleResolution $locale): TranslationResult
            {
                return new TranslationResult(
                    status: 'found',
                    value: $text->map[$locale->used] ?? null,
                    usedLocale: $locale->used,
                    wasFallback: false,
                );
            }
        };

        $intlContributor = new LocalizedFieldContributor(
            projector: new LocalizedFieldProjector($translationReader),
            locales: $localeValidator,
            source: $intlSource,
        );

        $composite = new CompositeProjection([$cfContributor, $intlContributor]);
        $fieldsSchema = $composite->describe($context);
        $snapshotCalls = 0; // Reset after describe()

        $policy = new class implements FieldUsePolicy
        {
            public function plan(DataScope $scope, EntityHandle $entity, FieldUseRequest $request): FieldUsePlan
            {
                return FieldUsePlan::unconditional(str_repeat('6', 64));
            }
        };

        // Hit #1 can read both cfFieldId and intlFieldId; Hit #2 can ONLY read intlFieldId.
        $authz = new class($cfFieldId) implements DataScopeAuthorizer
        {
            public function __construct(private readonly string $cfFieldId) {}

            public function authorize(DataScope $scope, RecordRef $record, FieldSelection $fields, FieldUse $use): DataScopeAccessDecision
            {
                if ($record->id === 'rec-02' && $fields->fields === [$this->cfFieldId]) {
                    return new DataScopeAccessDecision(allowed: false, reasonCode: 'denied');
                }

                return new DataScopeAccessDecision(allowed: true, reasonCode: 'ok');
            }
        };

        $candidates = [];
        $sourceRecords = [];
        $target = new IndexTarget(
            scope: $scope,
            entity: $entity,
            backend: 'postgres',
            cluster: 'primary',
            generation: 1,
            uid: IndexTarget::uidFor(scope: $scope, entity: $entity, backend: 'postgres', cluster: 'primary', generation: 1),
            mappingDigest: $fieldsSchema->revision,
        );
        for ($i = 1; $i <= 50; $i++) {
            $id = sprintf('rec-%02d', $i);
            $ref = new RecordRef(entity: 'article', id: $id);
            $candidates[] = new Candidate(generation: $target, record: $ref, documentId: $target->documentId($ref));
            $sourceRecords[] = new SourceRecord(record: $ref, revision: str_repeat('7', 64), values: new ProjectedValues([]));
        }

        $source = new class($sourceRecords) implements SearchSource
        {
            /** @param list<SourceRecord> $records */
            public function __construct(private readonly array $records) {}

            public function page(DataScope $scope, EntityHandle $entity, ?RecordRef $after, int $limit): RecordBatch
            {
                throw new \RuntimeException('Unused.');
            }

            public function load(DataScope $scope, RecordRefs $records): SourceRecords
            {
                return new SourceRecords($this->records);
            }
        };

        $query = new SearchQuery(
            entity: $entity,
            fields: [$cfFieldId, $intlFieldId],
            limit: 50,
        );
        $plan = SearchPlan::compile(context: $context, query: $query, schema: $fieldsSchema, policy: $policy);

        $hydrator = new AuthorizedHydrator(source: $source, projection: $composite, authorization: $authz);
        $loaded = $hydrator->hydrate(context: $context, plan: $plan, query: $query, candidates: $candidates);

        self::assertCount(50, $loaded->hits);
        // 1 describe() + 1 projectMany() snapshot = 2 calls (not 100+).
        self::assertSame(2, $snapshotCalls);
        self::assertSame(1, $readManyCalls);
        self::assertSame(1, $loadManyCalls);

        // Hit #1 gets both fields; Hit #2 does NOT leak cfFieldId!
        self::assertSame('cf-rec-01', $loaded->hits[0]->projection->values[$cfFieldId]);
        self::assertSame('loc-rec-01', $loaded->hits[0]->projection->values[$intlFieldId]);
        self::assertArrayNotHasKey($cfFieldId, $loaded->hits[1]->projection->values);
        self::assertSame('loc-rec-02', $loaded->hits[1]->projection->values[$intlFieldId]);
    }
}
