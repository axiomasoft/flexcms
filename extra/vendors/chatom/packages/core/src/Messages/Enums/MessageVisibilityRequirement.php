<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum MessageVisibilityRequirement: string
{
    case Stream = 'stream';
    case Viewer = 'viewer';
}
