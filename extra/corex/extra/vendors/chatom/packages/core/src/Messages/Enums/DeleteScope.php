<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Packman\Attributes\Api;

/**
 * Scope of a message deletion: hide it only for the actor, or remove it for
 * every member of the channel.
 */
#[Api(since: '1.0')]
enum DeleteScope: string
{
    case SelfOnly = 'self';
    case Everyone = 'everyone';
}
