<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Commerz\CheckoutAdapter;
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Data\PlaceOrderInput;

final readonly class PlaceOrder
{
    public function __construct(private CartAccess $access, private StoreBinding $binding, private CheckoutAdapter $checkout) {}

    public function handle(SiteScope $site, Viewer $viewer, PlaceOrderInput $input): PlacementReceipt
    {
        return $this->access->write($site, $viewer, function () use ($site, $viewer, $input): PlacementReceipt {
            $refs = $this->binding->resolve($site);
            $cart = new CartId($input->cartId);
            $this->access->assertOwned($site, $viewer, $cart);
            $closed = config('storefront.salesOpen') !== true;
            $result = $this->checkout->confirm($site, $viewer, $refs, $input);
            // Saved replays (placed or rejected) bypass new-sale restriction; any new key rolls back with 403.
            if ($closed && ! $result->replayed) {
                throw new Denied('store_restricted');
            }

            return $result;
        });
    }
}
