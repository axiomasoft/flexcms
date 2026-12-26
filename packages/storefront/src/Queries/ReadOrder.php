<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Queries;

use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\Principal;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Commerz\CheckoutAdapter;
use FlexStore\Storefront\Commerz\StoreBinding;
use Illuminate\Support\Facades\Auth;

final readonly class ReadOrder
{
    public function __construct(
        private StoreBinding $binding,
        private CartAccess $access,
        private AccessChecker $permissions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(SiteScope $site, Viewer $viewer, OrderId $id): array
    {
        $refs = $this->binding->resolve($site);
        $accepted = Sales::confirmedCheckout()->acceptedForOrder($id);
        if ($accepted === null || ($accepted->terms['testMode'] ?? null) !== true) {
            throw new Denied('hidden', 404);
        }
        if ($viewer->equals(Viewer::guest())) {
            $this->access->assertOwned($site, $viewer, $accepted->cart);
        } elseif ($viewer->equals(Viewer::authenticated($site))) {
            $user = Auth::user();
            if (! $user instanceof Principal || ! $this->permissions->allowed($user, SitesModule::NODE, 'orders')) {
                throw new Denied;
            }
        } else {
            throw new Denied('hidden', 404);
        }
        $order = Sales::orders()->find($id);
        if ($order->channel->value !== $refs->channel || ! $order->cart->equals($accepted->cart)) {
            throw new Denied('hidden', 404);
        }

        return [
            'orderId' => $id->value, 'testMode' => true, 'acceptedAt' => $accepted->acceptedAt->format(DATE_ATOM),
            'total' => CheckoutAdapter::money($accepted->total), 'terms' => $accepted->terms,
            'atAcceptance' => ['order' => 'placed', 'payment' => 'unpaid', 'fulfillment' => 'unfulfilled'],
            'current' => ['order' => $order->state->value, 'payment' => $order->paymentState->value,
                'fulfillment' => $order->fulfillmentState->value],
        ];
    }
}
