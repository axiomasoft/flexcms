<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

use InvalidArgumentException;
use RuntimeException;

final class DeliveryException extends RuntimeException
{
    /** @var list<string> */
    public const array SAFE_CODES = [
        'missing_delivery_context',
        'unsupported_event_version',
        'invalid_event_payload',
        'missing_order',
        'test_mode_mismatch',
        'receiver_disabled',
        'delivery_paused',
        'invalid_receiver_target',
        'stale_epoch',
        'stale_epoch_response',
        'invalid_signature',
        'invalid_response_headers',
        'clock_skew_exceeded',
        'attempt_mismatch',
        'delivery_mismatch',
        'receipt_mismatch',
        'hash_mismatch',
        'receiver_conflict',
        'receiver_rejected',
        'receiver_unavailable',
        'lookup_unavailable',
        'transport_error',
        'max_attempts_exceeded',
        'lease_exhausted_needs_review',
        'blocked_missing_order',
    ];

    public function __construct(
        public readonly string $reasonCode,
        public readonly bool $permanent,
        public readonly ?int $httpStatus = null,
    ) {
        if (! in_array($reasonCode, self::SAFE_CODES, true)) {
            throw new InvalidArgumentException('Unsafe delivery reason code.');
        }
        parent::__construct($reasonCode);
    }

    public static function permanent(string $reasonCode, ?int $httpStatus = null): self
    {
        return new self($reasonCode, true, $httpStatus);
    }

    public static function transient(string $reasonCode, ?int $httpStatus = null): self
    {
        return new self($reasonCode, false, $httpStatus);
    }
}
