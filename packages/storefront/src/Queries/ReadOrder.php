<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Queries;

use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use FlexCMS\Sites\{Denied, SiteScope, Viewer};
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Commerz\{CheckoutAdapter, StoreBinding};

final readonly class ReadOrder
{
    public function __construct(private StoreBinding $binding, private CartAccess $access) {}

    public function handle(SiteScope $site, Viewer $viewer, OrderId $id): array
    {
        $refs = $this->binding->resolve($site);
        $accepted = Sales::confirmedCheckout()->acceptedForOrder($id);
        if (!$accepted || ($accepted->terms['testMode'] ?? null) !== true) {
            throw new Denied('hidden', 404);
        }
        $this->access->assertOwned($site, $viewer, $accepted->cart);
        $order = Sales::orders()->find($id);
        if ($order->channel->value !== $refs->channel || !$order->cart->equals($accepted->cart)) {
            throw new Denied('hidden', 404);
        }
        return [
            'orderId' => $id->value, 'testMode' => true, 'acceptedAt' => $accepted->acceptedAt->format(DATE_ATOM),
            'total' => CheckoutAdapter::money($accepted->total), 'terms' => $accepted->terms,
            'current' => ['order' => $order->state->value, 'payment' => $order->paymentState->value,
                'fulfillment' => $order->fulfillmentState->value],
        ];
    }
}
