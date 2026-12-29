<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Orders\Data\OrderId;
use DateTimeImmutable;
use Packman\Attributes\Api;

/** Immutable accepted offer snapshot linked to a placed order (excludes private execution_refs). */
#[Api(since: '0.1')]
final readonly class AcceptedOffer
{
    /** @param  array<string, mixed>  $terms */
    public function __construct(
        public string $offerId,
        public OrderId $orderId,
        public CartId $cart,
        public int $cartVersion,
        public string $termsVersion,
        public array $terms,
        public string $termsHash,
        public Money $total,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $acceptedAt,
    ) {}
}
