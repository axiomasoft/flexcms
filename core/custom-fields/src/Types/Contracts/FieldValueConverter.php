<?php

declare(strict_types=1);

namespace Flex\CustomFields\Types\Contracts;

use Flex\CustomFields\Schemas\Data\FieldDefinition;
use Flex\CustomFields\Types\Data\FieldValue;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface FieldValueConverter
{
    public function convert(FieldValue $value, FieldDefinition $from, FieldDefinition $to): FieldValue;
}
