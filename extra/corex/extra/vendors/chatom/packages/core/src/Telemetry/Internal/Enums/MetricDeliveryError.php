<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Enums;

use Packman\Attributes\Internal;

/** Closed delivery error label. Operator JSON may still show the stored diagnostic token. */
#[Internal]
enum MetricDeliveryError: string
{
    case None = 'none';
    case HandlerException = 'handler_exception';
    case UnsupportedVersion = 'unsupported_version';
    case RedriveExpired = 'redrive_expired';
    case TenantMismatch = 'tenant_mismatch';
    case ScopeStale = 'scope_stale';
    case MissingHandler = 'missing_handler';
    case Other = 'other';

    public static function fromCode(?string $code): self
    {
        return match ($code) {
            null, '' => self::None,
            'DELIVERY_HANDLER_EXCEPTION' => self::HandlerException,
            'DELIVERY_PAYLOAD_VERSION_UNSUPPORTED' => self::UnsupportedVersion,
            'DELIVERY_REDRIVE_EXPIRED' => self::RedriveExpired,
            'DELIVERY_TENANT_MISMATCH' => self::TenantMismatch,
            'DELIVERY_SCOPE_STALE' => self::ScopeStale,
            'DELIVERY_HANDLER_MISSING', 'DELIVERY_HANDLER_UNAVAILABLE' => self::MissingHandler,
            default => self::tryFrom($code) ?? self::Other,
        };
    }
}
