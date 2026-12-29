<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Money\Money;
use Commerz\Sales\Orders\Data\OrderId;
use DateTimeImmutable;
use Packman\Attributes\Api;

/**
 * Immutable outcome of `ConfirmedCheckout::confirm()` persisted in `cmz_operation_receipts`.
 *
 * Replaying the same idempotency key always returns this exact acceptance or sticky domain rejection
 * without re-reading mutable order state or re-running pricing/inventory checks.
 */
#[Api(since: '0.1')]
final readonly class PlacementReceipt
{
    public const string STATUS_PLACED = 'placed';

    public const string STATUS_REJECTED = 'rejected';

    public function __construct(
        public string $status,
        public ?OrderId $orderId,
        public ?string $orderNumber,
        public string $offerId,
        public int $cartVersion,
        public ?int $convertedCartVersion,
        public string $termsHash,
        public ?Money $total,
        public ?string $eventId,
        public ?DateTimeImmutable $acceptedAt,
        public ?string $rejectionCode = null,
        public ?string $rejectionMessage = null,
        public bool $replayed = false,
        public bool $testMode = false,
    ) {}

    public function isPlaced(): bool
    {
        return $this->status === self::STATUS_PLACED;
    }

    public function asReplayed(): self
    {
        return new self(
            $this->status,
            $this->orderId,
            $this->orderNumber,
            $this->offerId,
            $this->cartVersion,
            $this->convertedCartVersion,
            $this->termsHash,
            $this->total,
            $this->eventId,
            $this->acceptedAt,
            $this->rejectionCode,
            $this->rejectionMessage,
            true,
            $this->testMode,
        );
    }
}
