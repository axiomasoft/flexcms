<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Sales\Carts\Data\CartId;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\CheckoutAdapter;
use FlexStore\Storefront\Data\DemoRefs;

final readonly class QuoteCart extends CartCommand
{
    protected const string OPERATION = 'storefront.quote.v1';

    protected const int FIELDS = 2;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array
    {
        $cartId = $input['cartId'] ?? null;
        $expectedVersion = $input['expectedVersion'] ?? null;
        if (! is_string($cartId) || ! is_int($expectedVersion)) {
            throw new \InvalidArgumentException;
        }

        return app(CheckoutAdapter::class)->quote($site, $viewer, $refs, new CartId($cartId), $expectedVersion);
    }
}
