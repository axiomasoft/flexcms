<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

final readonly class OfferSelection
{
    /** @param list<string> $ids */
    public function __construct(public array $ids) {}
}
