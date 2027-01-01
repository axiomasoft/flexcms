<?php

declare(strict_types=1);

namespace Flex\Extensions\Enums;

/** States of a request after the first successful lease acquisition. */
enum RequestStage: string
{
    case Claimed = 'claimed';
    case Verified = 'verified';
    case Prepared = 'prepared';
    case Enabled = 'enabled';
    case Rejected = 'rejected';

    public function accepts(self $next): bool
    {
        return match ($this) {
            self::Claimed => $next === self::Verified || $next === self::Rejected,
            self::Verified => $next === self::Prepared || $next === self::Rejected,
            self::Prepared => $next === self::Enabled || $next === self::Rejected,
            self::Enabled, self::Rejected => false,
        };
    }
}
