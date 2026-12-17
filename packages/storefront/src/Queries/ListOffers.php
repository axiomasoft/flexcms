<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Queries;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Facades\Commerz;
use Commerz\Operations\Contracts\{SaleTermsGuard, Transactions};
use Commerz\Ports\Prices\Contracts\PriceResolver;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Data\{AvailabilityLine, CheckAvailability};
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\{Denied, SiteScope, SitesModule, Viewer};
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Contracts\OfferSource;
use FlexStore\Storefront\Data\{OfferItem, OfferList, OfferSelection};
use Packman\Modules\Contracts\Registry\ModuleRegistry;

final readonly class ListOffers
{
    public function __construct(
        private OfferSource $source,
        private StoreBinding $binding,
        private Transactions $transactions,
        private SaleTermsGuard $guard,
        private Sellables $sellables,
        private PriceResolver $prices,
        private StockAvailability $stock,
    ) {}

    public function forPage(SiteScope $scope, Viewer $viewer): array
    {
        return $this->handle($scope, $viewer, new OfferSelection(['v1']))->items;
    }

    public function handle(SiteScope $scope, Viewer $viewer, OfferSelection $selection): OfferList
    {
        if ($viewer != Viewer::guest() || !app()->bound(SiteScope::class)
            || app(SiteScope::class) != $scope || app(Viewer::class) != $viewer) {
            throw new Denied;
        }
        return $this->read($scope, $viewer, $selection);
    }

    /** Editorial entry: retain the authenticated viewer and recheck live preview rights. */
    public function forPreview(SiteScope $scope, Viewer $viewer): array
    {
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope
            || !app()->bound(Viewer::class) || app(Viewer::class) != $viewer) {
            throw new Denied('hidden', 404);
        }
        if ($viewer == Viewer::guest() || $viewer != Viewer::authenticated($scope)) {
            throw new Denied;
        }
        $user = auth()->user();
        $principal = app(SiteUserProvider::class)->member($scope, $user->principalId(), $user->version);
        if (!app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())
            || !app(AccessChecker::class)->allowed($principal, SitesModule::NODE, 'preview')) {
            throw new Denied;
        }

        return $this->read($scope, $viewer, new OfferSelection(['v1']))->items;
    }

    private function read(SiteScope $scope, Viewer $viewer, OfferSelection $selection): OfferList
    {
        $refs = $this->binding->resolve($scope);
        $ids = $this->source->select($scope, $viewer, $selection);
        // W1 has exactly one trusted mapping, even for mixed or repeated candidates.
        if (!in_array('v1', $ids, true) || !in_array('v1', $selection->ids, true)) {
            return new OfferList([]);
        }
        return $this->transactions->run(function () use ($refs) {
            $this->guard->shared();
            $context = $refs->context();
            Commerz::channels()->assertActive($context->channel, $context->currency);
            $listing = Catalog::listings()->find(new ProductId($refs->product), $context->channel);
            if (!$listing->isAvailableAt($context->at)) {
                return new OfferList([]);
            }
            $ref = $refs->sellable();
            $item = $this->sellables->resolveMany([$ref], $context)[$refs->v1];
            if (!$item->purchasable || $item->sku !== config('storefront.sku')) {
                return new OfferList([]);
            }
            $price = $this->prices->resolveMany([new ResolvePrice($ref, 1)], $context)[0]->unit;
            $stock = $this->stock->check(new CheckAvailability($context->channel, [new AvailabilityLine($ref, 1)]));
            return new OfferList([new OfferItem('v1', $item->name,
                ['minor' => (string) $price->amountMinor, 'currency' => $price->currency->code],
                config('storefront.salesOpen') === true && $stock->line($ref)?->available > 0,
            )]);
        });
    }
}
