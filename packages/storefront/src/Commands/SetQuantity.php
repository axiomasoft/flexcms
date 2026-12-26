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
    protected const OPERATION = 'storefront.quantity.v1';

    protected const FIELDS = 4;

    protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array
    {
        [, $allowed] = $this->binding->offered($site, $viewer);
        $alias = $input['variantId'] ?? null;
        if (! is_string($alias) || ! isset($allowed[$alias]) || ! is_int($input['quantity'] ?? null)
            || $input['quantity'] < 0 || $input['quantity'] > 100000) {
            throw new \InvalidArgumentException;
        }

        return $this->result(Sales::conditionalCartChanges()->quantity(new ChangeQuantity(
            new CartId($input['cartId']), $input['expectedVersion'], $allowed[$alias], $input['quantity'],
        )));
    }
}
