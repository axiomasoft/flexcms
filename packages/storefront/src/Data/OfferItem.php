<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

final readonly class OfferItem
{
    /**
     * @param  array{minor: string, currency: string}  $price
     */
    public function __construct(
        public string $variantId,
        public string $title,
        public array $price,
        public bool $available,
    ) {}
}
