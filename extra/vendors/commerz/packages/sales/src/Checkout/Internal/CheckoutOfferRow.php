<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Money\Money;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/** Stored row from `cmz_checkout_offers`. */
#[Internal]
final readonly class CheckoutOfferRow
{
    /**
     * @param  array<string, mixed>  $terms
     * @param  array<string, mixed>  $executionRefs
     */
    public function __construct(
        public string $offerId,
        public string $cartId,
        public int $cartVersion,
        public string $scopeRef,
        public string $subjectRef,
        public string $termsVersion,
        public array $terms,
        public string $termsHash,
        public array $executionRefs,
        public Money $total,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $expiresAt,
        public ?string $acceptedOrderId,
        public ?DateTimeImmutable $acceptedAt,
    ) {}
}
