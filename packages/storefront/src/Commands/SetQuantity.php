<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Sales\Carts\Data\{CartId, ChangeQuantity};
use Commerz\Sales\Facades\Sales;
use FlexCMS\Sites\{SiteScope, Viewer};
use FlexStore\Storefront\Data\DemoRefs;

final readonly class SetQuantity extends CartCommand
{
    protected const OPERATION = 'storefront.quantity.v1';
    protected const FIELDS = 4;

    protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array
    {
        if (($input['variantId'] ?? null) !== 'v1' || !is_int($input['quantity'] ?? null)
            || $input['quantity'] < 0 || $input['quantity'] > 100000) {
            throw new \InvalidArgumentException;
        }
        return $this->result(Sales::conditionalCartChanges()->quantity(new ChangeQuantity(
            new CartId($input['cartId']), $input['expectedVersion'], $refs->sellable(), $input['quantity'],
        )));
    }
}
