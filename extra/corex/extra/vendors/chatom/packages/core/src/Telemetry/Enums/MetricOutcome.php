<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Closed outcome labels for command, delivery, and recovery signals.
 *
 * @api
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum MetricOutcome: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case Replayed = 'replayed';
    case Conflict = 'conflict';
    case Rejected = 'rejected';
    case Delivered = 'delivered';
    case Retryable = 'retryable';
    case Dead = 'dead';
    case Suppressed = 'suppressed';
    case VersionMismatch = 'version_mismatch';
    case Expired = 'expired';
    case Unauthorized = 'unauthorized';
    case Drift = 'drift';
    case Ok = 'ok';

    public static function fromReceipt(string $code): self
    {
        return match ($code) {
            'created' => self::Created,
            'unchanged' => self::Unchanged,
            'replayed' => self::Replayed,
            'fingerprint_mismatch', 'fingerprint_version' => self::Conflict,
            default => self::Rejected,
        };
    }

    public static function fromDeliveryStatus(string $status): self
    {
        return match ($status) {
            'delivered' => self::Delivered,
            'retryable', 'failed' => self::Retryable,
            'dead' => self::Dead,
            'suppressed' => self::Suppressed,
            default => self::Rejected,
        };
    }
}
