<?php

declare(strict_types=1);

namespace Flex\CustomFields\Values\Data;

use Flex\CustomFields\Schemas\Data\FieldId;
use Flex\CustomFields\Types\Data\FieldInput;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class SetField
{
    public function __construct(public FieldId $field, public FieldInput $input) {}
}
