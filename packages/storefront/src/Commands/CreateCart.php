<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Sales\Carts\Data\CreateCart as Create;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Data\DemoRefs;

final readonly class CreateCart extends CartCommand
{
    protected const string OPERATION = 'storefront.create_cart.v1';

    protected const int FIELDS = 0;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array
    {
        $cart = Sales::carts()->create(new Create($refs->context()));
        $this->access->bind($site, $viewer, $cart->id);

        return $this->result($cart);
    }
}
