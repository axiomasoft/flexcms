<?php

declare(strict_types=1);

namespace Flex\CustomFields\Values\Data;

use Flex\CustomFields\Schemas\Data\SchemaRevision;
use Flex\CustomFields\Types\Data\FieldValue;
use Flex\Foundation\Data\Data\RecordRef;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FieldValueSnapshot
{
    /** @param array<string,FieldValue> $values */
    public function __construct(public RecordRef $record, public SchemaRevision $schemaRevision, public DocumentRevision $valueRevision, public array $values) {}
}
