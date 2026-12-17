<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

enum VerificationPurpose: string
{
    case Entitlement = 'entitlement.v1';
    case Release = 'release.v1';
    case StudioRelease = 'release.v1:studio';
    case Delivery = 'delivery.v1';
    case BlockData = 'block-data.v1';
    case TrustRoot = 'trust-root.v1';

    public function format(): string
    {
        return match ($this) {
            self::Entitlement => 'entitlement.v1',
            self::Release, self::StudioRelease => 'release.v1',
            self::Delivery => 'delivery.v1',
            self::BlockData => 'block-data.v1',
            self::TrustRoot => 'trust-root.v1',
        };
    }

    public function role(): string
    {
        return match ($this) {
            self::Entitlement => 'entitlement',
            self::Release => 'release',
            self::StudioRelease => 'studio_release',
            self::Delivery => 'delivery',
            self::BlockData => 'block_data',
            self::TrustRoot => 'trust_root',
        };
    }
}
