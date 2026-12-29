<?php

declare(strict_types=1);

namespace Chatom\Forum\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum ForumSearchOrder: string
{
    case Recent = 'recent';
    case Relevance = 'relevance';
}
