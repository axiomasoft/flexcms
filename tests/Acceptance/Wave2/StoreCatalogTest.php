<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Carts\Data\ChangeQuantity;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Exceptions\SellableNotPurchasable;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Facades\Sales;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Laravel\DatabaseScopeControl;
use CoreX\Context\Laravel\WorkAuthentication;
use Dom\HTMLDocument;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\ManageCatalog;
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Tests\SeedsStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 3).'/packages/storefront/tests/SeedsStorefront.php';
require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class StoreCatalogTest extends PublicationTestCase
{
    use SeedsStorefront;

    private const string URL = 'https://a.test/admin/catalog';

    protected function provisionSitesAndRoles(): void
    {
        // The W1 fixture grants orders but has never been upgraded to the T31 owner.
        if ($this->name() === 'testOrdersDoNotGrantCatalog') {
            parent::provisionSitesAndRoles();

            return;
        }
        $this->topology = tempnam(sys_get_temp_dir(), 't40-');
        putenv('SITES_TOPOLOGY='.$this->topology);
        $deployment = getenv('SITES_DEPLOYMENT');
        file_put_contents($this->topology, json_encode([
            'deployment' => $deployment, 'installation' => self::INSTALL,
            'appCluster' => getenv('T11_APP_CLUSTER'), 'controlCluster' => getenv('T11_CONTROL_CLUSTER'),
            'appDatabase' => getenv('DB_DATABASE'), 'controlDatabase' => getenv('DB_CONTROL_DATABASE'),
            'appRecovery' => 'app-volume', 'controlRecovery' => 'control-volume',
            'channels' => [self::SITE_A => ['storeId' => self::SITE_A, 'sellerId' => self::ACCOUNT, 'channel' => 'retail']],
        ], JSON_THROW_ON_ERROR));
        $binding = new PhysicalBinding($deployment, 'primary', 1, 'first', bin2hex(random_bytes(32)));
        DB::table('dlv_installations')->insert([
            'installation_id' => self::INSTALL, 'activation_id' => self::INSTALL, 'account_id' => self::ACCOUNT,
            'profile' => $this->profile, 'deployment_id' => $deployment, 'binding_id' => 'primary',
            'binding_generation' => 1, 'account_incarnation' => 'first', 'restore_epoch' => $binding->restoreEpoch,
            'stage' => 'installing', 'desired_release' => 'b1', 'active_release' => 'b1',
        ]);
        app(DatabaseScopeControl::class)->register(self::ACCOUNT, $binding);
        VerifiedInstall::run(function ($install) {
            $site = app(CreateFirstSite::class)->handle($install, new SiteSeed(self::SITE_A, 'a.test'));
            $admin = app(CreateFirstAdmin::class);
            $admin->subject($install, new FirstAdminInput($site->key, 'admin', 'admin-pass'));
            $this->siteA = $this->resolveSite('a');
            $this->adminA = app(SiteUserProvider::class)->member($this->siteA, self::ADMIN, 1);
            app(WorkAuthentication::class)->run($this->adminA, fn () => app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), function ($data) use ($admin, $install) {
                $admin->activate($install);
                DB::transaction(fn () => app(WorkScopeRunner::class)->run($data,
                    fn () => $admin->assign($install, $this->adminA)));
            }));
        });
        DB::table('dlv_installations')->update(['stage' => 'ready']);
        DB::purge('pgsql');
    }

    private function login(): DemoRefs
    {
        $refs = $this->installDemo();
        $this->post('https://a.test/admin/login', ['login_key' => 'admin', 'password' => 'admin-pass'])->assertStatus(302);

        return $refs;
    }

    public function test_orders_do_not_grant_catalog(): void
    {
        $this->login();
        $this->get('https://a.test/admin/orders')->assertStatus(200);
        $this->get('https://a.test/admin')->assertStatus(200)->assertDontSee('/admin/catalog');
        $this->get(self::URL)->assertStatus(403);
        $this->post(self::URL, ['action' => []])->assertStatus(403);
        $this->asAdminA(function () {
            try {
                app(ManageCatalog::class)->submit($this->siteA, fn () => self::fail('Unauthorized payload read'));
                self::fail('Direct submission was allowed');
            } catch (Denied $e) {
                self::assertSame(403, $e->getCode());
            }
        });
        self::assertSame(0, DB::table('str_catalog_requests')->count());
        $this->assertCleanScopeTickets();
    }

    private function product(): array
    {
        return ['action' => 'create', 'key' => (string) Str::uuid(), 'name' => 'Чайная пара', 'handle' => 'tea',
            'sku_a' => 'TEA-01', 'price_a' => '15000', 'stock_a' => '4',
            'sku_b' => 'TEA-02', 'price_b' => '19000', 'stock_b' => '7'];
    }

    private function state(DemoRefs $refs, string $sku): array
    {
        $variant = Catalog::variants()->findBySku($sku);
        $item = Inventory::items()->findBySku($sku);
        $stock = Inventory::stock()->level($item->id, new LocationId($refs->location));
        $price = Pricing::prices()->resolveMany([new ResolvePrice($variant->sellable, 1)], $refs->context())[0]->unit;
        $movements = DB::table('cmz_stock_movements')->where('stock_item_id', $item->id->value)
            ->where('location_id', $refs->location)->where('kind', 'receipt')->orderBy('balance_after')->pluck('delta')->all();

        return [$price->amountMinor, $price->currency->code, $stock->onHand, $movements];
    }

    public function test_panel_and_accepted_history(): void
    {
        $this->post('https://foreign.test/admin/catalog', ['action' => []])->assertStatus(404);
        $this->get(self::URL)->assertStatus(403);
        $refs = $this->login();
        $receipt = DB::table('dlv_steps')->where('step', 'storefront.v1')->sole();
        $this->get('https://a.test/admin')->assertStatus(200)->assertSee('/admin/catalog');
        $html = $this->get(self::URL)->assertStatus(200)->assertSee('name="sku_b"', false)->getContent();
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('details form');
        self::assertSame('/admin/catalog', $form->getAttribute('action'));
        $create = $this->product();
        $create['key'] = $form->querySelector('input[name="key"]')->getAttribute('value');
        $this->post(self::URL, $create)->assertStatus(200)->assertSee('tea-a')->assertSee('tea-b');
        $this->post(self::URL, $create)->assertStatus(200)->assertHeader('Idempotent-Replayed', 'true');
        $this->get(self::URL.'?search=TEA-02')->assertStatus(200)->assertSee('Чайная пара')->assertSee('TEA-02')
            ->assertDontSee('TEA-01')->assertSee('Цена 19000 коп.')->assertSee('На складе 7 шт.');
        $aliases = app(StoreBinding::class)->aliases($this->siteA);
        self::assertSame(['v1', 'tea-a', 'tea-b'], array_keys($aliases));
        self::assertSame($refs->v1, (string) $aliases['v1']);
        $a = Catalog::variants()->findBySku('TEA-01');
        $b = Catalog::variants()->findBySku('TEA-02');
        self::assertEquals($a->product, $b->product);
        self::assertEquals([$a->sellable, $b->sellable], [$aliases['tea-a'], $aliases['tea-b']]);
        self::assertSame([15000, 'RUB', 4, [4]], $this->state($refs, 'TEA-01'));
        self::assertSame([19000, 'RUB', 7, [7]], $this->state($refs, 'TEA-02'));

        self::assertSame('shop/tea', Catalog::routes()->findCanonical($refs->context()->channel, 'ru',
            'product', $a->product->value)->slug);
        [$order, $pending] = $this->accept($refs, $b->sellable);
        $checkout = Sales::confirmedCheckout();
        $accepted = $checkout->acceptedForOrder($order);
        self::assertSame('tea-b', $accepted->terms['lines'][0]['alias']);
        $withdraw = ['key' => (string) Str::uuid(), 'action' => 'withdraw', 'alias' => 'tea-b'];
        $this->post(self::URL, $withdraw)->assertStatus(200)->assertSee('Предложение снято')->assertSee('Снят с продажи');
        $this->post(self::URL, $withdraw)->assertStatus(200)->assertHeader('Idempotent-Replayed', 'true');
        self::assertTrue(app(Sellables::class)->resolve($a->sellable, $refs->context())->purchasable);
        self::assertFalse(app(Sellables::class)->resolve($b->sellable, $refs->context())->purchasable);
        try {
            $this->asAdminA(fn () => app(Transactions::class)->run(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), fn () => $checkout->quote($pending))));
            self::fail('A withdrawn SKU was quoted');
        } catch (SellableNotPurchasable $error) {
            self::assertEquals($b->sellable, $error->sellable);
        }
        self::assertEquals($accepted, $checkout->acceptedForOrder($order));
        self::assertEquals($aliases, app(StoreBinding::class)->aliases($this->siteA));
        self::assertEquals($receipt, DB::table('dlv_steps')->where('step', 'storefront.v1')->sole());
        $this->assertCleanScopeTickets();
    }

    /** T40 checks the owner's accepted snapshot directly. Public basket selection belongs to T41. */
    private function accept(DemoRefs $refs, SellableRef $second): array
    {
        return $this->asAdminA(fn () => app(Transactions::class)->run(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($refs, $second) {
            $cart = Sales::carts()->create(new CreateCart($refs->context()));
            $changes = Sales::conditionalCartChanges();
            $cart = $changes->quantity(new ChangeQuantity($cart->id, $cart->version, $second, 1));
            $cart = $changes->pickup(new ChangePickup($cart->id, $cart->version,
                new PickupChoice('pickup', DeliveryMode::LocalPickup, 'local', 'p1')));
            $options = ['scopeRef' => self::INSTALL.'/'.self::SITE_A, 'subjectRef' => hash('sha256', 't40'),
                'testMode' => true, 'aliases' => [(string) $second => 'tea-b'], 'sellerRef' => config('storefront.seller')];
            $checkout = Sales::confirmedCheckout();
            $quote = $checkout->quote(new QuoteOffer($cart->id, $cart->version, ...$options));
            $receipt = $checkout->confirm(new ConfirmOffer($cart->id, $quote->offerId, $quote->cartVersion,
                $quote->termsHash, $quote->total, IdempotencyKey::of((string) Str::uuid()), ...$options));
            self::assertTrue($receipt->isPlaced(), $receipt->rejectionCode ?? '');
            $pending = Sales::carts()->create(new CreateCart($refs->context()));
            $pending = $changes->quantity(new ChangeQuantity($pending->id, $pending->version, $second, 1));

            return [$receipt->orderId, new QuoteOffer($pending->id, $pending->version, ...$options)];
        })));
    }

    public function test_conflicts_rollback_and_lost_receipt(): void
    {
        $refs = $this->login();
        config(['storefront.testMode' => false]);
        $this->post(self::URL, ['action' => []])->assertStatus(404);
        config(['storefront.testMode' => true]);
        $this->post(self::URL, $this->product() + ['channel' => 'elsewhere'])->assertStatus(422);
        $this->post(self::URL, array_replace($this->product(), ['sku_b' => config('storefront.sku')]))->assertStatus(409);
        self::assertSame(0, DB::table('str_catalog_links')->count());
        self::assertSame([129900, 'RUB', 1, [1]], $this->state($refs, 'MUG-01'));
        $this->post(self::URL, $this->product())->assertStatus(200);
        $this->post(self::URL, array_replace($this->product(), ['name' => 'Занятый адрес', 'sku_a' => 'A', 'sku_b' => 'B']))
            ->assertStatus(409);
        $save = ['action' => 'save', 'key' => (string) Str::uuid(), 'alias' => 'tea-b', 'price' => '20500', 'stock' => '3'];
        $before = $this->assertCleanScopeTickets();
        $armed = true;
        DB::listen(function ($query) use (&$armed) {
            if ($armed && str_contains($query->sql, 'insert into "cmz_price_history"')) {
                $armed = false;
                self::assertTrue($query->connection->getPdo()->inTransaction());
                throw new Denied('after_price', 409);
            }
        });
        $this->post(self::URL, $save)->assertStatus(409);
        self::assertFalse($armed);
        self::assertSame([...$before, 'rolled-back'], $this->assertCleanScopeTickets());
        self::assertSame([19000, 'RUB', 7, [7]], $this->state($refs, 'TEA-02'));
        self::assertFalse(DB::table('str_catalog_requests')->where('request_id', $save['key'])->exists());
        $this->post(self::URL, $save)->assertStatus(200);
        $receipt = ['stock_item_id' => Inventory::items()->findBySku('TEA-02')->id->value,
            'location_id' => $refs->location, 'kind' => 'receipt', 'delta' => 3];
        $committed = $this->readInFreshConnection('cmz_stock_movements', $receipt)['rows'];
        self::assertCount(1, $committed);
        self::assertSame(10, $committed[0]['balance_after']);
        $this->post(self::URL, $save)->assertStatus(200)->assertHeader('Idempotent-Replayed', 'true')
            ->assertSee('Цена 20500 коп.')->assertSee('Приход 3 шт.')->assertSee('На складе 10 шт.');
        self::assertSame($committed, $this->readInFreshConnection('cmz_stock_movements', $receipt)['rows']);
        $this->post(self::URL, array_replace($save, ['stock' => '4']))->assertStatus(409);
        $this->post(self::URL, array_replace($save, ['price' => '20501']))->assertStatus(409);
        self::assertSame([20500, 'RUB', 10, [7, 3]], $this->state($refs, 'TEA-02'));
        $this->assertCleanScopeTickets();
    }
}
