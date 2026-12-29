<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum MessageReadConsistency: string
{
    case Snapshot = 'snapshot';
    case CurrentLocked = 'current_locked';
}
