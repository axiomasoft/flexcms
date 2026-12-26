<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Queries;

use Commerz\Facades\Commerz;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Ports\Prices\Contracts\PriceResolver;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Data\AvailabilityLine;
use Commerz\Ports\Stock\Data\CheckAvailability;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\CheckoutAdapter;
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Data\OfferItem;
use FlexStore\Storefront\Data\OfferList;
use FlexStore\Storefront\Data\OfferSelection;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

final readonly class ListOffers
{
    public function __construct(
        private StoreBinding $binding,
        private Transactions $transactions,
        private Sellables $sellables,
        private PriceResolver $prices,
        private StockAvailability $stock,
    ) {}

    public function forPage(SiteScope $scope, Viewer $viewer): array
    {
        return $this->handle($scope, $viewer)->items;
    }

    public function handle(SiteScope $scope, Viewer $viewer, ?OfferSelection $selection = null): OfferList
    {
        if ($viewer != Viewer::guest() || ! app()->bound(SiteScope::class)
            || app(SiteScope::class) != $scope || app(Viewer::class) != $viewer) {
            throw new Denied;
        }
        if ($selection !== null && (count($selection->ids) > 24 || ! array_is_list($selection->ids)
            || ! array_all($selection->ids, static fn ($id) => is_string($id) && preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $id)))) {
            throw new \InvalidArgumentException;
        }

        return $this->read($scope, $viewer, $selection);
    }

    /** Editorial entry: retain the authenticated viewer and recheck live preview rights. */
    public function forPreview(SiteScope $scope, Viewer $viewer): array
    {
        if (! app()->bound(SiteScope::class) || app(SiteScope::class) != $scope
            || ! app()->bound(Viewer::class) || app(Viewer::class) != $viewer) {
            throw new Denied('hidden', 404);
        }
        if ($viewer == Viewer::guest() || $viewer != Viewer::authenticated($scope)) {
            throw new Denied;
        }
        $user = auth()->user();
        $principal = app(SiteUserProvider::class)->member($scope, $user->principalId(), $user->version);
        if (! app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())
            || ! app(AccessChecker::class)->allowed($principal, SitesModule::NODE, 'preview')) {
            throw new Denied;
        }

        return $this->read($scope, $viewer)->items;
    }

    private function read(SiteScope $scope, Viewer $viewer, ?OfferSelection $selection = null): OfferList
    {
        return $this->transactions->run(function () use ($scope, $viewer, $selection) {
            [$refs, $allowed] = $this->binding->offered($scope, $viewer);
            $variants = [];
            foreach ($selection?->ids ?? array_keys($allowed) as $alias) {
                if (isset($allowed[$alias])) {
                    $variants[$alias] = $allowed[$alias];
                }
            }
            if (! $variants) {
                return new OfferList([]);
            }

            $context = $refs->context();
            Commerz::channels()->assertActive($context->channel, $context->currency);
            $snapshots = $this->sellables->resolveMany(array_values($variants), $context);
            $visible = $prices = $lines = [];
            foreach ($variants as $alias => $ref) {
                $item = $snapshots[(string) $ref];
                if (! $item->purchasable || ($alias === 'v1' && $item->sku !== config('storefront.sku'))) {
                    continue;
                }
                $visible[$alias] = $item;
                $prices[] = new ResolvePrice($ref, 1);
                $lines[] = new AvailabilityLine($ref, 1);
            }
            if (! $visible) {
                return new OfferList([]);
            }

            $units = $this->prices->resolveMany($prices, $context);
            $stock = $this->stock->check(new CheckAvailability($context->channel, $lines));
            $items = [];
            foreach ($visible as $alias => $item) {
                $i = count($items);
                $title = $item->name.($item->options ? ' · '.implode(', ', $item->options) : '');
                $items[] = new OfferItem($alias, $title, CheckoutAdapter::money($units[$i]->unit),
                    config('storefront.salesOpen') === true && $stock->lines[$i]->available > 0);
            }

            return new OfferList($items);
        });
    }
}
