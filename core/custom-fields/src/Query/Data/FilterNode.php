<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Query\Data;

use FlexCMS\CustomFields\Schemas\Data\FieldId;
use FlexCMS\CustomFields\Types\Data\FieldInput;
use FlexCMS\CustomFields\Types\Enums\FieldOperator;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FilterNode
{
    public function __construct(public FieldId $field, public FieldOperator $operator, public ?FieldInput $operand = null)
    {
        if (in_array($operator, [FieldOperator::IsNull, FieldOperator::IsAbsent], true) !== ($operand === null)) {
            throw new InvalidArgumentException('Field filter operand has the wrong arity.');
        }
    }
}
