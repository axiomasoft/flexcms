<?php

declare(strict_types=1);

namespace Flex\CustomFields\Types\Contracts;

use Flex\CustomFields\Schemas\Data\FieldDefinition;
use Flex\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Internal;

#[Internal]
interface FieldConversions
{
    public function convert(JsonDocument $document, FieldDefinition $from, FieldDefinition $to, ?string $converterId, ?int $converterVersion): JsonDocument;
}
