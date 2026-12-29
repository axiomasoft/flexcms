<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum MessageHistoryOrder: string
{
    case CreatedAtDescending = 'created_at_desc';
    case PositionDescending = 'position_desc';
}
