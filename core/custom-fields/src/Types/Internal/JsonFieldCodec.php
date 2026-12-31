<?php

declare(strict_types=1);

namespace Flex\CustomFields\Types\Internal;

use Flex\CustomFields\Types\Contracts\FieldCodec;
use Flex\CustomFields\Types\Data\FieldValue;
use Flex\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Internal;

#[Internal]
final class JsonFieldCodec implements FieldCodec
{
    public function encode(FieldValue $value): JsonDocument
    {
        return $value->document;
    }

    public function decode(JsonDocument $document): FieldValue
    {
        return new FieldValue($document);
    }
}
