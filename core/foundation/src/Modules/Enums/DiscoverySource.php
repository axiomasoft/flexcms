<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Enums;

/**
 * Deterministic discovery order for modules: core -> official -> studio -> marketplace -> bundled extensions.
 */
enum DiscoverySource: string
{
    case Core = 'core';
    case Official = 'official';
    case Studio = 'studio';
    case Marketplace = 'marketplace';
    case Bundled = 'bundled';

    /** @return list<self> */
    public static function ordered(): array
    {
        return [
            self::Core,
            self::Official,
            self::Studio,
            self::Marketplace,
            self::Bundled,
        ];
    }

    /** @return list<string> */
    public static function orderedValues(): array
    {
        return array_map(
            static fn (self $source): string => $source->value,
            self::ordered(),
        );
    }

    public function precedence(): int
    {
        return match ($this) {
            self::Core => 0,
            self::Official => 1,
            self::Studio => 2,
            self::Marketplace => 3,
            self::Bundled => 4,
        };
    }
}
