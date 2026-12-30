<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Data;

use FlexCMS\CustomFields\Types\Data\FieldOperatorSet;
use FlexCMS\CustomFields\Types\Data\FieldTypeId;
use FlexCMS\Foundation\Data\Enums\FieldUse;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class FieldProjectionShape
{
    /** @param list<FieldUse> $uses */
    public function __construct(public FieldId $id, public FieldTypeId $type, public array $uses, public ?FieldOperatorSet $operators, public bool $localized) {}
}
