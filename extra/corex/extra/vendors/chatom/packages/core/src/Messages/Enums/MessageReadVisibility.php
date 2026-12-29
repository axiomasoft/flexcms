<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum MessageReadVisibility: string
{
    case Visible = 'visible';
    case Withheld = 'withheld';
    case Deleted = 'deleted';
    case Missing = 'missing';
}
