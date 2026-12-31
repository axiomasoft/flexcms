<?php

declare(strict_types=1);

namespace Flex\CustomFields\Query\Data;

use Flex\CustomFields\Schemas\Data\FieldId;
use Flex\CustomFields\Schemas\Data\SchemaRevision;
use Flex\CustomFields\Types\Enums\FieldOperator;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FilterPlan
{
    /** @param ?list<string> $recordIds */
    public function __construct(public EntityHandle $entity, public FieldId $field, public FieldOperator $operator, public ?JsonDocument $operand, public SchemaRevision $schemaRevision, public string $mappingDigest, public string $scopeFingerprint, public string $policyWitness, public ?array $recordIds) {}
}
