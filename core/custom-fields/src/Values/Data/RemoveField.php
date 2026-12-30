<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Values\Data;

use FlexCMS\CustomFields\Schemas\Data\FieldId;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class RemoveField
{
    public function __construct(public FieldId $field) {}
}
