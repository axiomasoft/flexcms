<?php

declare(strict_types=1);

namespace Chatom\Http\Enums;

use Packman\Attributes\Api;

/**
 * Optional HTTP endpoint groups of the core adapters. A group's routes load only when `chatom.route.endpoints`
 * lists its value; the drivers behind them are registered regardless.
 */
#[Api(since: '1.0')]
enum EndpointGroup: string
{
    case Presence = 'presence';
    case Typing = 'typing';
    case Search = 'search';
}
