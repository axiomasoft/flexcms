<?php

declare(strict_types=1);

namespace CoreX\Media\Enums;

enum AssetStatus: string
{
    case Uploading = 'uploading';
    case Scanning = 'scanning';
    case Active = 'active';
    case Quarantined = 'quarantined';
    case Revoked = 'revoked';
}
