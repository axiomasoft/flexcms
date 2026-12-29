<?php

declare(strict_types=1);

namespace Chatom\Forum\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ForumTopicViewerState
{
    public function __construct(public bool $unread, public int $unreadCount, public bool $muted) {}
}
