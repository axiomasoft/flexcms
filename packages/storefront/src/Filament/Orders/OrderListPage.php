<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Filament\Orders;

use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\ListOrders;
use CoreX\Access\Contracts\AccessChecker;
use FlexCMS\Sites\{Denied, SiteScope, SitesModule};
use FlexStore\Storefront\Commerz\StoreBinding;
use Illuminate\Http\Response;

final class OrderListPage
{
    public function __invoke(StoreBinding $binding, AccessChecker $access): Response
    {
        if (!$access->allowed(auth()->user(), SitesModule::NODE, 'orders')) {
            throw new Denied;
        }
        $refs = $binding->resolve(app(SiteScope::class));
        $orders = [];
        foreach (Sales::orders()->list(new ListOrders(channel: $refs->context()->channel))->items as $row) {
            $accepted = Sales::confirmedCheckout()->acceptedForOrder($row->id);
            if (($accepted?->terms['testMode'] ?? null) !== true) {
                continue;
            }
            $order = Sales::orders()->find($row->id);
            if ($order->channel->value === $refs->channel && $accepted->cart->equals($order->cart)) {
                $orders[] = ['id' => $row->id->value, 'terms' => $accepted->terms, 'date' => $accepted->acceptedAt,
                    'state' => [$order->state->value, $order->paymentState->value, $order->fulfillmentState->value]];
            }
        }
        return response()->view('storefront::orders', compact('orders'), 200, ['Cache-Control' => 'private, no-store']);
    }
}
