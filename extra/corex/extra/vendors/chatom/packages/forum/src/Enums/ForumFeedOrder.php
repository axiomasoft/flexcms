<?php

declare(strict_types=1);

namespace Chatom\Forum\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum ForumFeedOrder: string
{
    case Hot = 'hot';
    case Top = 'top';
    case Latest = 'latest';
    case New = 'new';
}
