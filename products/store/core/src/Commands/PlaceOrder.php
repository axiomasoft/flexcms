<?php

declare(strict_types=1);

namespace FlexStore\Core\Commands;

use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Access\CartAccess;
use FlexStore\Core\Commerz\CheckoutAdapter;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Data\PlaceOrderInput;
use FlexStore\Core\Exceptions\StoreDenied;

final readonly class PlaceOrder
{
    public function __construct(
        private CartAccess $access,
        private StoreBinding $binding,
        private CheckoutAdapter $checkout,
        private SaleTermsGuard $guard,
    ) {}

    public function handle(ExecutionContext $context, Principal $principal, PlaceOrderInput $input): PlacementReceipt
    {
        return $this->access->write($context, $principal, function () use ($context, $principal, $input): PlacementReceipt {
            // K09 §1-2: acquire SaleTermsGuard::shared() BEFORE reading domain rows under READ COMMITTED.
            $this->guard->shared();
            $refs = $this->binding->resolve($context);
            $cart = new CartId($input->cartId);
            $this->access->assertOwned($context, $principal, $cart);
            $closed = config('store.salesOpen') !== true;
            $result = $this->checkout->confirm($context, $principal, $refs, $input);
            // Saved replays (placed or rejected) bypass new-sale restriction; any new key rolls back with 403.
            if ($closed && ! $result->replayed) {
                throw new StoreDenied('store_restricted');
            }

            return $result;
        });
    }
}
