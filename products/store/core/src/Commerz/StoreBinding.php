<?php

declare(strict_types=1);

namespace FlexStore\Core\Commerz;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Configuration\CommerzOptions;
use Commerz\Facades\Commerz;
use Commerz\Identity\SellableRef;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Stores\Data\StoreId;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Contracts\OfferSource;
use FlexStore\Core\Contracts\PathAvailabilityChecker;
use FlexStore\Core\Contracts\StoreContextResolver;
use FlexStore\Core\Contracts\StoreInstallationProvider;
use FlexStore\Core\Data\DemoRefs;
use FlexStore\Core\Data\OfferSelection;
use FlexStore\Core\Exceptions\StoreDenied;
use FlexStore\Core\Support\StoreChannel;
use FlexStore\Core\Support\StrictJson;
use Illuminate\Support\Facades\DB;

final readonly class StoreBinding
{
    public function __construct(
        private StoreContextResolver $contextResolver,
        private StoreInstallationProvider $installations,
        private PathAvailabilityChecker $paths,
    ) {}

    public function assertSite(ExecutionContext $context): void
    {
        $this->contextResolver->assertCurrent($context);
        $channel = StoreChannel::fromContext($context);
        $defaultLocale = (string) config('store.default_locale', config('store.locale', 'ru'));

        if ($context->locale !== $defaultLocale
            || ! is_array($channel)
            || ($channel['storeId'] ?? null) !== $context->scope->scopeId
            || ($channel['sellerId'] ?? null) !== $context->tenantId
            || ($channel['channel'] ?? null) !== config('store.channel')) {
            throw new StoreDenied('store', 404);
        }
        if (config('store.testMode') === false && config('store.sandbox_mode') !== false) {
            throw new StoreDenied('store', 404);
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

    public function assertFreePath(ExecutionContext $context, ?string $slug = null): void
    {
        $target = $slug ?? (string) config('store.slug', 'shop/catalog');
        if (! $this->paths->isAvailable($context, $target)) {
            throw new StoreDenied('slug_conflict', 409);
        }
    }

    public function resolve(ExecutionContext $context): DemoRefs
    {
        $this->assertSite($context);
        $row = $this->installations->findCompletedStep($context, 'storefront.v1');
        $requireSandbox = (bool) config('store.sandbox_mode', true);
        if ($row !== null) {
            try {
                $refs = StrictJson::decodeObject($row->result_refs);
            } catch (\InvalidArgumentException) {
                throw new StoreDenied('store');
            }
            if (! hash_equals($row->postcondition_digest, StrictJson::digest($refs))
                || ($requireSandbox && ($refs['testMode'] ?? null) !== true)) {
                throw new StoreDenied('store');
            }

            /** @var array{store: string, channel: string, product: string, v1: string, priceList: string, item: string, location: string, method: string, testMode: bool} $refs */
            return new DemoRefs(
                store: $refs['store'],
                channel: $refs['channel'],
                product: $refs['product'],
                v1: $refs['v1'],
                priceList: $refs['priceList'],
                item: $refs['item'],
                location: $refs['location'],
                method: $refs['method'],
                testMode: $refs['testMode'],
            );
        }

        $dynamic = config('store.refs.'.$context->scope->scopeId);
        if (is_array($dynamic) && (! $requireSandbox || ($dynamic['testMode'] ?? null) === true)) {
            /** @var array{store: string, channel: string, product: string, v1: string, priceList: string, item: string, location: string, method: string, testMode: bool} $dynamic */
            return new DemoRefs(
                store: $dynamic['store'],
                channel: $dynamic['channel'],
                product: $dynamic['product'],
                v1: $dynamic['v1'],
                priceList: $dynamic['priceList'],
                item: $dynamic['item'],
                location: $dynamic['location'],
                method: $dynamic['method'],
                testMode: $dynamic['testMode'],
            );
        }

        throw new StoreDenied('store', 404);
    }

    /**
     * Stable identities including withdrawn variants. Sale eligibility belongs to Sellables.
     *
     * @return array<string, SellableRef>
     */
    public function aliases(ExecutionContext $context): array
    {
        return $this->links($context, $this->resolve($context));
    }

    /** @return array{DemoRefs, array<string, SellableRef>} */
    public function offered(ExecutionContext $context, Principal $principal): array
    {
        if (! app()->bound(ExecutionContext::class)
            || ! app(ExecutionContext::class)->equals($context)) {
            throw new StoreDenied('hidden', 404);
        }
        $refs = $this->resolve($context);
        app(SaleTermsGuard::class)->shared();
        $links = $this->links($context, $refs);
        $ids = app(OfferSource::class)->select($context, $principal, new OfferSelection(array_map(strval(...), array_keys($links))));
        $allowed = [];
        foreach ($ids as $id) {
            if (isset($links[$id])) {
                $allowed[$id] = $links[$id];
            }
        }

        return [$refs, $allowed];
    }

    /** @return array<string, SellableRef> */
    private function links(ExecutionContext $context, DemoRefs $refs): array
    {
        $aliases = ['v1' => $refs->sellable()];
        $links = DB::table('str_catalog_links')->where([
            'installation_id' => $context->installationId,
            'site_id' => $context->scope->scopeId,
            'channel_id' => $refs->channel,
        ])->orderBy('alias')->pluck('sellable', 'alias');

        foreach ($links as $alias => $ref) {
            $aliasKey = (string) $alias;
            if (isset($aliases[$aliasKey])) {
                throw new StoreDenied('binding_conflict', 409);
            }
            $aliases[$aliasKey] = SellableRef::fromString((string) $ref);
        }
        if (count(array_unique($aliases, SORT_STRING)) !== count($aliases)) {
            throw new StoreDenied('binding_conflict', 409);
        }

        return $aliases;
    }

    /** Recheck identity without restoring publication, pricing or inventory. */
    public function verify(DemoRefs $refs): void
    {
        $sku = (string) config('store.sku', '');
        $variant = Catalog::variants()->findBySku($sku);
        $channel = Commerz::channels()->find($refs->context()->channel);
        $store = Commerz::stores()->find(new StoreId($refs->store));
        if ((string) $variant->sellable !== $refs->v1 || $variant->product->value !== $refs->product
            || $channel->store->value !== $refs->store || $channel->code !== config('store.channel')
            || $store->code !== config('store.store')) {
            throw new StoreDenied('binding_conflict', 409);
        }
    }
}
