<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Types\Internal;

use FlexCMS\CustomFields\Types\Contracts\FieldCodec;
use FlexCMS\CustomFields\Types\Data\FieldValue;
use FlexCMS\Foundation\Data\Data\JsonDocument;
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
