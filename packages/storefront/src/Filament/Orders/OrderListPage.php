<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Filament\Orders;

use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Data\AcceptedOffer;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\ListOrders;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderView;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\Principal;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexStore\Storefront\Commerz\StoreBinding;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

final class OrderListPage
{
    public function __invoke(StoreBinding $binding, AccessChecker $access): Response
    {
        $user = Auth::user();
        if (! $user instanceof Principal || ! $access->allowed($user, SitesModule::NODE, 'orders')) {
            throw new Denied;
        }
        $refs = $binding->resolve(app(SiteScope::class));

        // Sales::orders()->list() already returns complete OrderView objects, eliminating N+1 find() calls.
        /** @var array<string, OrderView> $ordersById */
        $ordersById = [];
        foreach (Sales::orders()->list(new ListOrders(channel: $refs->context()->channel))->items as $order) {
            if ($order->channel->value === $refs->channel) {
                $ordersById[$order->id->value] = $order;
            }
        }

        $acceptedByOrder = $this->loadAcceptedOffers(Sales::confirmedCheckout(), $ordersById);
        $orders = [];
        foreach ($ordersById as $orderId => $order) {
            $accepted = $acceptedByOrder[$orderId] ?? null;
            if (($accepted?->terms['testMode'] ?? null) !== true || ! $accepted->cart->equals($order->cart)) {
                continue;
            }
            $orders[] = [
                'id' => $order->id->value,
                'terms' => $accepted->terms,
                'date' => $accepted->acceptedAt,
                'state' => [$order->state->value, $order->paymentState->value, $order->fulfillmentState->value],
            ];
        }

        return response()->view('storefront::orders', ['orders' => $orders], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Batch-loads accepted offer receipts when supported by the checkout contract;
     * otherwise fetches each unique order ID once without duplicate lookups.
     *
     * @param  array<string, OrderView>  $ordersById
     * @return array<string, ?AcceptedOffer>
     */
    private function loadAcceptedOffers(ConfirmedCheckout $checkout, array $ordersById): array
    {
        if ($ordersById === []) {
            return [];
        }

        $ids = array_map(static fn (OrderView $o): OrderId => $o->id, array_values($ordersById));
        if (method_exists($checkout, 'acceptedForOrders')) {
            /** @var array<string, ?AcceptedOffer> $batched */
            $batched = $checkout->acceptedForOrders($ids);

            return $batched;
        }

        $out = [];
        foreach ($ordersById as $orderId => $order) {
            $out[$orderId] = $checkout->acceptedForOrder($order->id);
        }

        return $out;
    }
}
