<?php

declare(strict_types=1);

namespace Chatom\Events\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Who may receive the bytes. An integration endpoint has no viewer.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum EventAudience: string
{
    case Shared = 'shared';
    case Viewer = 'viewer';
    case Presence = 'presence';
    case Process = 'process';
}
