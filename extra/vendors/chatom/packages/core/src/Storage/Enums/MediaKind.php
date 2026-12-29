<?php

declare(strict_types=1);

namespace Chatom\Storage\Enums;

use Packman\Attributes\Api;

/**
 * The closed set of file kinds a message can carry. The values are the strings stored in `attachments.type`.
 */
#[Api(since: '1.0')]
enum MediaKind: string
{
    case Image = 'image';
    case Document = 'document';
    case Voice = 'voice';
    case Video = 'video';
}
