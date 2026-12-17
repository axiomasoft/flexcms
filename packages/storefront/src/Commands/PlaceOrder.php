<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Sites\{Denied, SiteScope, Viewer};
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Commerz\{CheckoutAdapter, StoreBinding};
use FlexStore\Storefront\Data\PlaceOrderInput;

final readonly class PlaceOrder
{
    public function __construct(private CartAccess $access, private StoreBinding $binding, private CheckoutAdapter $checkout) {}

    public function handle(SiteScope $site, Viewer $viewer, PlaceOrderInput $input): PlacementReceipt
    {
        return $this->access->write($site, $viewer, function () use ($site, $viewer, $input) {
            $refs = $this->binding->resolve($site);
            $cart = new CartId($input->cartId);
            $this->access->assertOwned($site, $viewer, $cart);
            $closed = config('storefront.salesOpen') !== true;
            if ($closed && Sales::carts()->find($cart)->state !== CartState::Converted) {
                throw new Denied('store_restricted');
            }
            $result = $this->checkout->confirm($site, $viewer, $refs, $input);
            if ($closed && !$result->replayed) {
                throw new Denied('store_restricted');
            }
            return $result;
        });
    }
}
