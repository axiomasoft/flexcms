<?php

declare(strict_types=1);

namespace Chatom\Operations\Enums;

use Packman\Attributes\Api;

/**
 * Product codes for one receipt attempt. These are stable strings, not
 * exception class names. HTTP status is owned by a later item.
 */
#[Api(since: '1.0')]
enum ReceiptCode: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case Replayed = 'replayed';
    case FingerprintMismatch = 'fingerprint_mismatch';
    case FingerprintVersion = 'fingerprint_version';
    case RolledBack = 'rolled_back';
    case InFlight = 'in_flight';

    public function conflicts(): bool
    {
        return $this === self::FingerprintMismatch || $this === self::FingerprintVersion;
    }
}
