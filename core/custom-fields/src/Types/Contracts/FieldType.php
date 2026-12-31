<?php

declare(strict_types=1);

namespace Flex\CustomFields\Types\Contracts;

use Flex\CustomFields\Schemas\Data\FieldDefinition;
use Flex\CustomFields\Types\Data\FieldInput;
use Flex\CustomFields\Types\Data\FieldOperatorSet;
use Flex\CustomFields\Types\Data\FieldTypeDescriptor;
use Flex\CustomFields\Types\Data\FieldTypeId;
use Flex\CustomFields\Types\Data\FieldValue;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface FieldType
{
    public function id(): FieldTypeId;

    public function definition(): FieldTypeDescriptor;

    public function normalize(FieldInput $input, FieldDefinition $field): FieldValue;

    public function operators(FieldDefinition $field): FieldOperatorSet;
}
