<?php

declare(strict_types=1);

namespace Flex\Extensions\Enums;

/** Profiles in the signed block-data contract. Only the host can opt into a supported profile. */
enum ActivationProfile: string
{
    case Disabled = 'disabled';
    case Cms = 'cms';
    case Store = 'store';

    public function accepts(string $profile): bool
    {
        return $this !== self::Disabled && $profile === $this->value;
    }
}
