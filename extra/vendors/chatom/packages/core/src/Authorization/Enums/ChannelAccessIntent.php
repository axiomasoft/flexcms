<?php

declare(strict_types=1);

namespace Chatom\Authorization\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum ChannelAccessIntent: string
{
    case Read = 'read';
    case Write = 'write';
}
