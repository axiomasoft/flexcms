<?php

declare(strict_types=1);

namespace Chatom\Plugins\Enums;

use Packman\Attributes\Api;

/** The infrastructure ports a plugin may supply a named driver for; the values are the `chatom.drivers.<kind>` keys. */
#[Api(since: '1.0')]
enum DriverKind: string
{
    case Storage = 'storage';

    case Push = 'push';

    case Search = 'search';

    case Presence = 'presence';

    case Broadcast = 'broadcast';
}
