<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commerz;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Configuration\CommerzOptions;
use Commerz\Facades\Commerz;
use Commerz\Identity\SellableRef;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Stores\Data\StoreId;
use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Contracts\OfferSource;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Data\OfferSelection;
use FlexStore\Storefront\Support\StoreChannel;
use Illuminate\Support\Facades\DB;

final class StoreBinding
{
    public function assertSite(SiteScope $site): void
    {
        app(ResolveSite::class)->assertCurrent($site);
        $channel = StoreChannel::fromScope($site);
        $sandboxMode = (bool) config('storefront.sandbox_mode', config('storefront.testMode', true));
        $defaultLocale = (string) config('storefront.default_locale', config('storefront.locale', 'ru'));
        if (! $sandboxMode && config('storefront.testMode') === false) {
            // Production non-sandbox mode allowed when explicitly configured.
        }
        if ($site->locale !== $defaultLocale
            || ! is_array($channel)
            || ($channel['storeId'] ?? null) !== $site->siteId || ($channel['sellerId'] ?? null) !== $site->accountId
            || ($channel['channel'] ?? null) !== config('storefront.channel')) {
            throw new Denied('store', 404);
        }
        if (config('storefront.testMode') === false && config('storefront.sandbox_mode') !== false) {
            throw new Denied('store', 404);
        }
    }

    public function assertTransaction(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'pgsql' || ! $db->getPdo()->inTransaction()
            || DB::connection(app(CommerzOptions::class)->connection) !== $db
            || ! app(Transactions::class)->inTransaction()) {
            throw new \LogicException('split_connection');
        }
    }

    public function assertFreePath(SiteScope $site, ?string $slug = null): void
    {
        $slug ??= config('storefront.slug');
        if (app(PageConsumers::class)->hasPublishedSlug($site, $slug)
            || (app()->bound(GenerationRepository::class)
                && app(GenerationRepository::class)->resolveRoute($site, $site->locale, '/'.$slug) !== null)) {
            throw new Denied('slug_conflict', 409);
        }
    }

    public function resolve(SiteScope $site): DemoRefs
    {
        $this->assertSite($site);
        $row = app(InstallationMarkerReader::class)->findCompletedStep($site, 'storefront.v1');
        $requireSandbox = (bool) config('storefront.sandbox_mode', true);
        if ($row !== null && property_exists($row, 'result_refs') && property_exists($row, 'postcondition_digest')
            && is_string($row->result_refs) && is_string($row->postcondition_digest)) {
            $refs = CanonicalJson::decodeStrict($row->result_refs);
            if (! hash_equals($row->postcondition_digest, CanonicalJson::digest($refs))
                || ($requireSandbox && ($refs['testMode'] ?? null) !== true)) {
                throw new Denied('store');
            }

            return new DemoRefs(...$refs);
        }

        $dynamic = $site->attribute('commerce.refs') ?? config('storefront.refs.'.$site->siteId);
        if (is_array($dynamic) && (! $requireSandbox || ($dynamic['testMode'] ?? null) === true)) {
            return new DemoRefs(...$dynamic);
        }

        throw new Denied('store', 404);
    }

    /**
     * Stable identities including withdrawn variants. Sale eligibility belongs to Sellables.
     *
     * @return array<string, SellableRef>
     */
    public function aliases(SiteScope $site): array
    {
        return $this->links($site, $this->resolve($site));
    }

    /** @return array{DemoRefs, array<string, SellableRef>} Site and source visibility, before Commerz sale checks. */
    public function offered(SiteScope $site, Viewer $viewer): array
    {
        if (! app()->bound(SiteScope::class) || ! app()->bound(Viewer::class)
            || ! app(SiteScope::class)->equals($site)
            || ! app(Viewer::class)->equals($viewer)) {
            throw new Denied('hidden', 404);
        }
        $refs = $this->resolve($site);
        app(SaleTermsGuard::class)->shared();
        $links = $this->links($site, $refs);
        $ids = app(OfferSource::class)->select($site, $viewer, new OfferSelection(array_map(strval(...), array_keys($links))));
        $allowed = [];
        foreach ($ids as $id) {
            if (isset($links[$id])) {
                $allowed[$id] = $links[$id];
            }
        }

        return [$refs, $allowed];
    }

    /**
     * @return array<string, SellableRef>
     */
    private function links(SiteScope $site, DemoRefs $refs): array
    {
        $aliases = ['v1' => $refs->sellable()];
        $links = DB::table('str_catalog_links')->where($site->key()->columns() + ['channel_id' => $refs->channel])
            ->orderBy('alias')->pluck('sellable', 'alias');
        foreach ($links as $alias => $ref) {
            $aliasKey = (string) $alias;
            if (isset($aliases[$aliasKey])) {
                throw new Denied('binding_conflict', 409);
            }
            $aliases[$aliasKey] = SellableRef::fromString((string) $ref);
        }
        if (count(array_unique($aliases, SORT_STRING)) !== count($aliases)) {
            throw new Denied('binding_conflict', 409);
        }

        return $aliases;
    }

    /** Recheck identity without restoring publication, pricing or inventory. */
    public function verify(DemoRefs $refs): void
    {
        $variant = Catalog::variants()->findBySku(config('storefront.sku'));
        $channel = Commerz::channels()->find($refs->context()->channel);
        $store = Commerz::stores()->find(new StoreId($refs->store));
        if ((string) $variant->sellable !== $refs->v1 || $variant->product->value !== $refs->product
            || $channel->store->value !== $refs->store || $channel->code !== config('storefront.channel')
            || $store->code !== config('storefront.store')) {
            throw new Denied('binding_conflict', 409);
        }
    }
}
