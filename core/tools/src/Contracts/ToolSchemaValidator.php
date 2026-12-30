<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Contracts;

use FlexCMS\Operations\Validation\Data\JsonObject;
use FlexCMS\Operations\Validation\Data\JsonValue;
use FlexCMS\Operations\Validation\Data\SchemaHandle;
use FlexCMS\Operations\Validation\Data\SchemaValidation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ToolSchemaValidator
{
    public function admit(JsonObject $schema, string $profile): SchemaHandle;

    public function validate(SchemaHandle $schema, JsonValue $value): SchemaValidation;
}
