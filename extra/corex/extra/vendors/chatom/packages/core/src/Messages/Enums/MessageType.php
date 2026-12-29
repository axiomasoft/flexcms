<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Packman\Attributes\Api;

/**
 * The kind (genus) of a message — its role in the channel, not its media.
 *
 * Media classification (image/video/voice/document) lives on companion metadata; a single message may carry several media values
 * type regardless of its MessageType.
 */
#[Api(since: '1.0')]
enum MessageType: string
{
    case Regular = 'regular';
    case System = 'system';
    case Ephemeral = 'ephemeral';
    case Error = 'error';
    case Deleted = 'deleted';
}
