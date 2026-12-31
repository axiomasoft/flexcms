<?php

declare(strict_types=1);

namespace Flex\Tools\Contracts;

use Flex\Operations\Validation\Data\JsonObject;
use Flex\Operations\Validation\Data\JsonValue;
use Flex\Operations\Validation\Data\SchemaHandle;
use Flex\Operations\Validation\Data\SchemaValidation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ToolSchemaValidator
{
    public function admit(JsonObject $schema, string $profile): SchemaHandle;

    public function validate(SchemaHandle $schema, JsonValue $value): SchemaValidation;
}
