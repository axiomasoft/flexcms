<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Validation\Laravel;

use FlexCMS\Operations\Validation\Data\JsonObject;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class JsonObjectFactory
{
    /**
     * @param  array<array-key, mixed>  $value
     */
    public static function fromArray(array $value): JsonObject
    {
        if ($value === []) {
            return new JsonObject('{}');
        }

        return new JsonObject(JsonCanonical::encode($value));
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public static function fromSchemaArray(array $schema): JsonObject
    {
        return self::fromArray($schema);
    }
}
