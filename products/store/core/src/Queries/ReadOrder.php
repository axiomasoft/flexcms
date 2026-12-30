<?php

declare(strict_types=1);

namespace FlexStore\Core\Queries;

use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Access\CartAccess;
use FlexStore\Core\Commerz\CheckoutAdapter;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Support\Facades\Auth;

final readonly class ReadOrder
{
    public function __construct(
        private StoreBinding $binding,
        private CartAccess $access,
        private AccessChecker $permissions,
    ) {}

    /** @return array<string, mixed> */
    public function handle(ExecutionContext $context, Principal $principal, OrderId $id): array
    {
        $refs = $this->binding->resolve($context);
        $accepted = Sales::confirmedCheckout()->acceptedForOrder($id);
        $requireSandbox = (bool) config('store.sandbox_mode', true);
        if ($accepted === null || ($requireSandbox && ($accepted->terms['testMode'] ?? null) !== true)) {
            throw new StoreDenied('hidden', 404);
        }
        if (CartAccess::isGuest($principal)) {
            $this->access->assertOwned($context, $principal, $accepted->cart);
        } else {
            $user = Auth::user();
            if (! $user instanceof Principal || ! $this->permissions->allowed($user, 'store.orders', 'orders')) {
                throw new StoreDenied;
            }
        }
        $order = Sales::orders()->find($id);
        if ($order->channel->value !== $refs->channel || ! $order->cart->equals($accepted->cart)) {
            throw new StoreDenied('hidden', 404);
        }

        return [
            'orderId' => $id->value,
            'testMode' => (bool) ($accepted->terms['testMode'] ?? false),
            'acceptedAt' => $accepted->acceptedAt->format(DATE_ATOM),
            'total' => CheckoutAdapter::money($accepted->total),
            'terms' => $accepted->terms,
            'atAcceptance' => ['order' => 'placed', 'payment' => 'unpaid', 'fulfillment' => 'unfulfilled'],
            'current' => [
                'order' => $order->state->value,
                'payment' => $order->paymentState->value,
                'fulfillment' => $order->fulfillmentState->value,
            ],
        ];
    }
}
