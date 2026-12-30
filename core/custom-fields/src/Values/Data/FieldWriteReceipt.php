<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Values\Data;

use FlexCMS\CustomFields\Schemas\Data\SchemaRevision;
use FlexCMS\Foundation\Data\Data\RecordRef;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FieldWriteReceipt
{
    public function __construct(public RecordRef $record, public SchemaRevision $schemaRevision, public DocumentRevision $valueRevision, public string $messageId, public string $operationKey, public string $receiptId) {}
}
