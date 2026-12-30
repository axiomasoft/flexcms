<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Types\Contracts;

use FlexCMS\CustomFields\Schemas\Data\FieldDefinition;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Internal;

#[Internal]
interface FieldConversions
{
    public function convert(JsonDocument $document, FieldDefinition $from, FieldDefinition $to, ?string $converterId, ?int $converterVersion): JsonDocument;
}
