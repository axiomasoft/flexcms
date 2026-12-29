<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * The built-in default space: shared-schema chatom_* tables (no prefix), the
 * application's user model as members, and the messaging channel type.
 * Every install ships with this space registered so the core works out of the
 * box.
 */
#[Internal]
final class DefaultSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('default')
            ->channelType('messaging');
    }
}
