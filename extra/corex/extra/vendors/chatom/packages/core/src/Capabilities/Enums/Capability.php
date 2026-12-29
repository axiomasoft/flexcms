<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Enums;

use Packman\Attributes\Api;

/**
 * Optional product capabilities whose read/write paths must stay absent-safe.
 */
#[Api(since: '1.0')]
enum Capability: string
{
    case Reactions = 'reactions';
    case Pins = 'pins';
    case Attachments = 'attachments';
    case ExtensionChildStorage = 'extension_child_storage';
}
