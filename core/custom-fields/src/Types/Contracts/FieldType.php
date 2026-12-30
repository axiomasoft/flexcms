<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Types\Contracts;

use FlexCMS\CustomFields\Schemas\Data\FieldDefinition;
use FlexCMS\CustomFields\Types\Data\FieldInput;
use FlexCMS\CustomFields\Types\Data\FieldOperatorSet;
use FlexCMS\CustomFields\Types\Data\FieldTypeDescriptor;
use FlexCMS\CustomFields\Types\Data\FieldTypeId;
use FlexCMS\CustomFields\Types\Data\FieldValue;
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
