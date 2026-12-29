<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * Domain outcome of one message mutation under lock.
 */
#[Internal]
enum MessageTransitionCode: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case StaleRevision = 'stale_revision';
    case InvalidIntent = 'invalid_intent';
}
