<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Definition\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum ResourceIdFormat
{
    case Uuid7;
    case Uuid;
    case Ulid;
    case Integer;
}
