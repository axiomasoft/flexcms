<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Values\Data;

use FlexCMS\CustomFields\Schemas\Data\SchemaRevision;
use FlexCMS\CustomFields\Types\Data\FieldValue;
use FlexCMS\Foundation\Data\Data\RecordRef;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FieldValueSnapshot
{
    /** @param array<string,FieldValue> $values */
    public function __construct(public RecordRef $record, public SchemaRevision $schemaRevision, public DocumentRevision $valueRevision, public array $values) {}
}
