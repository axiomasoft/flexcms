<?php

declare(strict_types=1);

namespace FlexStore\Core\Queries;

use Commerz\Facades\Commerz;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Ports\Prices\Contracts\PriceResolver;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Data\AvailabilityLine;
use Commerz\Ports\Stock\Data\CheckAvailability;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Access\CartAccess;
use FlexStore\Core\Commerz\CheckoutAdapter;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Data\OfferItem;
use FlexStore\Core\Data\OfferList;
use FlexStore\Core\Data\OfferSelection;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

final readonly class ListOffers
{
    public function __construct(
        private StoreBinding $binding,
        private Transactions $transactions,
        private Sellables $sellables,
        private PriceResolver $prices,
        private StockAvailability $stock,
        private AccessChecker $accessChecker,
    ) {}

    /** @return list<OfferItem> */
    public function forPage(ExecutionContext $context, Principal $principal): array
    {
        return $this->handle($context, $principal)->items;
    }

    public function handle(ExecutionContext $context, Principal $principal, ?OfferSelection $selection = null): OfferList
    {
        if (! CartAccess::isGuest($principal)
            || ! app()->bound(ExecutionContext::class)
            || ! app(ExecutionContext::class)->equals($context)) {
            throw new StoreDenied;
        }
        if ($selection instanceof OfferSelection && (count($selection->ids) > 24
            || ! array_all($selection->ids, static fn (string $id): bool => preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $id) === 1))) {
            throw new InvalidArgumentException;
        }

        return $this->read($context, $principal, $selection);
    }

    /** @return list<OfferItem> */
    public function forPreview(ExecutionContext $context, Principal $principal): array
    {
        if (! app()->bound(ExecutionContext::class)
            || ! app(ExecutionContext::class)->equals($context)) {
            throw new StoreDenied('hidden', 404);
        }
        if (CartAccess::isGuest($principal)) {
            throw new StoreDenied;
        }
        $user = Auth::guard()->user();
        if (! $user instanceof Principal || $user->principalId() !== $principal->principalId()) {
            throw new StoreDenied;
        }
        if (! $this->accessChecker->allowed($principal, 'store.preview', 'preview')) {
            throw new StoreDenied;
        }

        return $this->read($context, $principal)->items;
    }

    private function read(ExecutionContext $context, Principal $principal, ?OfferSelection $selection = null): OfferList
    {
        return $this->transactions->run(function () use ($context, $principal, $selection): OfferList {
            [$refs, $allowed] = $this->binding->offered($context, $principal);
            $variants = [];
            foreach ($selection instanceof OfferSelection ? $selection->ids : array_keys($allowed) as $alias) {
                if (isset($allowed[$alias])) {
                    $variants[$alias] = $allowed[$alias];
                }
            }
            if ($variants === []) {
                return new OfferList([]);
            }

            $commerceContext = $refs->context();
            Commerz::channels()->assertActive($commerceContext->channel, $commerceContext->currency);
            $snapshots = $this->sellables->resolveMany(array_values($variants), $commerceContext);
            $visible = $prices = $lines = [];
            foreach ($variants as $alias => $ref) {
                $item = $snapshots[(string) $ref];
                if (! $item->purchasable || ($alias === 'v1' && $item->sku !== config('store.sku'))) {
                    continue;
                }
                $visible[$alias] = $item;
                $prices[] = new ResolvePrice($ref, 1);
                $lines[] = new AvailabilityLine($ref, 1);
            }
            if ($visible === []) {
                return new OfferList([]);
            }

            $units = $this->prices->resolveMany($prices, $commerceContext);
            $stock = $this->stock->check(new CheckAvailability($commerceContext->channel, $lines));
            $items = [];
            foreach ($visible as $alias => $item) {
                $i = count($items);
                $title = $item->name.($item->options !== [] ? ' · '.implode(', ', $item->options) : '');
                $items[] = new OfferItem(
                    $alias,
                    $title,
                    CheckoutAdapter::money($units[$i]->unit),
                    config('store.salesOpen') === true && $stock->lines[$i]->available > 0,
                );
            }

            return new OfferList($items);
        });
    }
}
