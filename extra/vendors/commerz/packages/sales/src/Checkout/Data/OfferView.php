<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use DateTimeImmutable;
use Packman\Attributes\Api;

/** A persisted offer presented to the buyer for explicit confirmation (C7 / T0). */
#[Api(since: '0.1')]
final readonly class OfferView
{
    /** @param  array<string, mixed>  $terms  canonical public terms.v1 payload */
    public function __construct(
        public string $offerId,
        public CartId $cart,
        public int $cartVersion,
        public string $termsVersion,
        public array $terms,
        public string $termsHash,
        public Money $total,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $expiresAt,
    ) {}
}
