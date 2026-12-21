<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

final readonly class OfferList
{
    /** @param list<OfferItem> $items */
    public function __construct(public array $items) {}
}
