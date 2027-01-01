<?php

declare(strict_types=1);

namespace Flex\Sdk\Settings;

use Flex\Sdk\Operations\JsonSchemaValueObject;

/**
 * Pure contract for typed settings DTOs described by JSON Schema Draft 2020-12.
 * Schema extensions such as `x-flex-secret` and `x-flex-levels` are preserved in `schema()`.
 */
interface SettingsDtoContract extends JsonSchemaValueObject
{
    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public static function schema(): array;
}
