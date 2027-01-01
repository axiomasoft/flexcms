<?php

declare(strict_types=1);

namespace Flex\Extensions\Enums;

enum ExtensionAbility: string
{
    case Read = 'extensions.read';
    case Install = 'extensions.install';
    case Enable = 'extensions.enable';
    case Disable = 'extensions.disable';
}
