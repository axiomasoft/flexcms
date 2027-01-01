<?php

declare(strict_types=1);

namespace Flex\Extensions\Enums;

enum PackageAction: string
{
    case Install = 'install';
    case Enable = 'enable';
    case Disable = 'disable';

    public function ability(): ExtensionAbility
    {
        return match ($this) {
            self::Install => ExtensionAbility::Install,
            self::Enable => ExtensionAbility::Enable,
            self::Disable => ExtensionAbility::Disable,
        };
    }
}
