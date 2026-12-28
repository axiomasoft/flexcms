<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\ChangeQuantity;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Data\DemoRefs;

final readonly class SetQuantity extends CartCommand
{
    protected const string OPERATION = 'storefront.quantity.v1';

    protected const int FIELDS = 4;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array
    {
        [, $allowed] = $this->binding->offered($site, $viewer);
        $alias = $input['variantId'] ?? null;
        $cartId = $input['cartId'] ?? null;
        $expectedVersion = $input['expectedVersion'] ?? null;
        $quantity = $input['quantity'] ?? null;
        if (! is_string($alias) || ! isset($allowed[$alias]) || ! is_int($quantity)
            || $quantity < 0 || $quantity > 100000
            || ! is_string($cartId) || ! is_int($expectedVersion)) {
            throw new \InvalidArgumentException;
        }

        return $this->result(Sales::conditionalCartChanges()->quantity(new ChangeQuantity(
            new CartId($cartId), $expectedVersion, $allowed[$alias], $quantity,
        )));
    }
}
