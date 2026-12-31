<?php

declare(strict_types=1);

namespace Flex\CustomFields\Types\Contracts;

use Flex\CustomFields\Types\Data\FieldTypeId;
use Packman\Attributes\Internal;

#[Internal]
interface FieldTypes
{
    public function resolve(FieldTypeId $type, int $version): FieldType;

    public function converter(string $id, int $version): FieldValueConverter;
}
