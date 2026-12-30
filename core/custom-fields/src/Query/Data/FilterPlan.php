<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Query\Data;

use FlexCMS\CustomFields\Schemas\Data\FieldId;
use FlexCMS\CustomFields\Schemas\Data\SchemaRevision;
use FlexCMS\CustomFields\Types\Enums\FieldOperator;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FilterPlan
{
    /** @param ?list<string> $recordIds */
    public function __construct(public EntityHandle $entity, public FieldId $field, public FieldOperator $operator, public ?JsonDocument $operand, public SchemaRevision $schemaRevision, public string $mappingDigest, public string $scopeFingerprint, public string $policyWitness, public ?array $recordIds) {}
}
