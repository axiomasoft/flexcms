<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Tests;

use Commerz\Configuration\CommerzOptions;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Money\Money;
use Commerz\Operations\Fingerprint;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Pricing\Prices\Data\SetPrice;
use FlexCMS\Content\Documents\{NodeKind, PageBody, Placement, Slot};
use FlexCMS\Delivery\Installation\StorefrontStep;
use FlexCMS\Publication\Data\{ChangeSet, PublishInput};
use FlexCMS\Publication\{PreparePublication, Publish};
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\{Denied, SiteScope};
use FlexStore\Storefront\Contracts\OfferSource;
use FlexStore\Storefront\Data\{DemoRefs, OfferSelection};
use FlexStore\Storefront\Queries\ListOffers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\PreviousClient\Clients\NMinusOne;

require_once dirname(__DIR__, 4).'/tests/Feature/Publication/PublicationTestCase.php';

require_once dirname(__DIR__, 4).'/tests/PreviousClient/Clients/NMinusOne.php';

final class DemoSeedTest extends PublicationTestCase
{
    private function install(): DemoRefs
    {
        require_once base_path('packages/delivery/src/Installation/StorefrontStep.php');
        app()->instance('request', Request::create('https://a.test/'));
        DB::table('dlv_installations')->update(['stage' => 'installing']);
        try {
            return VerifiedInstall::run(fn ($install) => $this->asAdminA(fn () =>
                app(StorefrontStep::class)->handle($this->siteA, $install, self::INSTALL, hash('sha256', 'b1'))));
        } finally {
            DB::table('dlv_installations')->update(['stage' => 'ready']);
            auth()->forgetGuards();
            $this->assertCleanScopeTickets();
        }
    }

    private function available(DemoRefs $refs): int
    {
        return Inventory::stock()->level(new StockItemId($refs->item), new LocationId($refs->location))->available;
    }

    public function testProfile(): void
    {
        $store = $this->profile === 'store';
        self::assertSame($store, class_exists(ListOffers::class));
        self::assertSame($store, class_exists(CommerzOptions::class));
        self::assertSame($store, (bool) app()->getProvider(\App\Bridge\Boot\StorefrontServiceProvider::class));
        self::assertSame($store, config()->has('storefront'));
        self::assertSame($store, DB::table('pg_tables')->where('schemaname', 'public')->whereRaw("tablename ~ '^(cmz|str)_'")->exists());
        self::assertSame($store, DB::table('migrations')->whereRaw("migration ~ 'commerz|str_cart_access'")->exists());
        $routes = collect(app('router')->getRoutes())->map(fn ($route) => $route->uri());
        self::assertSame($store, $routes->contains('api/v1/offers'));
        self::assertSame($store, $routes->contains('admin/orders'));
        if (!$store) {
            self::assertFalse(DB::table('mod_modules')->whereRaw("name ~ '(commerz|storefront)'")->exists());
            self::assertFalse(is_dir(base_path('packages/storefront')));
            $this->getJson('https://a.test/api/v1/offers')->assertStatus(404);
        }
        $this->assertCleanScopeTickets();
    }

    public function testReceiptRollbackAndLostAck(): void
    {
        config(['database.connections.observer' => config('database.connections.pgsql')]);
        $observer = DB::connection('observer');
        $sql = 'select pg_backend_pid() as pid, pg_current_xact_id()::text as xid';
        $writes = [];
        DB::listen(function ($event) use (&$writes, $sql) {
            if (preg_match('/insert into "(cmz_stores|cmz_stock_movements|dlv_steps)"/i', $event->sql, $match)) {
                $writes[$match[1]] = $event->connection->selectOne($sql);
            }
        });
        $fail = true;
        $trace = [];
        app('events')->listen('installation.boundary', function ($name) use ($observer, &$fail, &$trace, &$writes, $sql) {
            if ($name !== 'effect.storefront') {
                return;
            }
            $journal = DB::selectOne($sql);
            $stock = $writes['cmz_stock_movements'];
            self::assertEquals($writes['cmz_stores'], $stock);
            self::assertEquals($journal, $stock);
            self::assertSame(1, DB::table('cmz_stock_movements')->count());
            self::assertSame(0, DB::table('dlv_steps')->count());
            $outside = $observer->transaction(function ($db) use ($sql) {
                self::assertSame(0, $db->table('cmz_stock_movements')->count());
                self::assertSame(0, $db->table('dlv_steps')->count());
                return $db->selectOne($sql);
            });
            self::assertNotSame($journal->pid, $outside->pid);
            self::assertNotSame($journal->xid, $outside->xid);
            $trace[] = compact('journal', 'stock', 'outside', 'fail');
            if ($fail) {
                throw new \RuntimeException('fault_after_receipt');
            }
        });
        try {
            $this->install();
            self::fail('Fault did not interrupt the step');
        } catch (\RuntimeException $e) {
            self::assertSame('fault_after_receipt', $e->getMessage());
        }
        foreach (['cmz_stores', 'cmz_stock_levels', 'cmz_stock_movements', 'dlv_steps'] as $table) {
            self::assertSame(0, $observer->table($table)->count());
        }
        $fail = false;
        $this->install(); // Lost response after commit.
        $refs = $this->install();
        self::assertCount(2, $trace);
        self::assertEquals($writes['cmz_stock_movements'], $writes['dlv_steps']);
        self::assertSame(1, $this->available($refs));
        self::assertSame(1, $observer->table('cmz_stock_movements')->count());
        self::assertSame(1, $observer->table('dlv_steps')->where('stage', 'done')->count());
        DB::purge('observer');
        $this->evidence('installation.json', json_encode(compact('trace', 'writes', 'refs'), JSON_THROW_ON_ERROR));
    }

    public function testSplitConnectionAndSlugConflict(): void
    {
        config(['database.connections.split' => config('database.connections.pgsql')]);
        $options = app(CommerzOptions::class);
        $this->app->instance(CommerzOptions::class, new CommerzOptions(connection: 'split'));
        try {
            $this->install();
            self::fail('Split connection must fail before receipt');
        } catch (\LogicException $e) {
            self::assertSame('split_connection', $e->getMessage());
        } finally {
            $this->app->instance(CommerzOptions::class, $options);
            DB::purge('split');
        }
        DB::table('sit_nodes')->insert($this->siteA->key()->columns() + [
            'id' => Str::uuid(), 'slug' => 'shop/cup', 'title' => 'CMS', 'published_title' => 'CMS',
        ]);
        try {
            $this->install();
            self::fail('Published path was overwritten');
        } catch (Denied $e) {
            self::assertSame('slug_conflict', $e->getMessage());
        }
        self::assertSame('CMS', DB::table('sit_nodes')->where('slug', 'shop/cup')->value('published_title'));
        self::assertSame(0, DB::table('cmz_stores')->count());
    }

    private function evidence(string $name, string $data): void
    {
        if ($dir = getenv('T15_EVIDENCE_DIR')) {
            file_put_contents($dir.'/'.$name, $data);
        }
    }

    public function testApi(): void
    {
        $refs = $this->install();
        $offers = $this->get('https://a.test/api/v1/offers?ids=v1')->assertStatus(200);
        $token = $offers->headers->get('X-CSRF-Token');
        $post = function ($path, $body, $key = null) use ($token) {
            return $this->withCredentials()->json("POST", 'https://a.test/api/v1/'.$path, $body, [
                'X-CSRF-Token' => $token, 'Idempotency-Key' => $key ?? (string) Str::uuid(),
            ], JSON_FORCE_OBJECT);
        };
        $this->postJson('https://foreign.test/api/v1/carts', ['unexpected' => true])->assertStatus(404);
        $this->postJson('https://b.test/api/v1/carts', ['unexpected' => true])->assertStatus(404);
        $this->postJson('https://a.test/api/v1/carts')->assertStatus(419);
        $post('carts', ['testMode' => false])->assertStatus(422);
        $cartKey = (string) Str::uuid();
        $cart = $post('carts', [], $cartKey)->assertStatus(201)->assertJsonPath('version', 1)->json('id');
        $post('carts', [], $cartKey)->assertStatus(201)->assertJsonPath('id', $cart);
        $subject = session('storefront.guest');
        $this->withSession(['storefront.guest' => bin2hex(random_bytes(32))]);
        $post("carts/$cart/quantity", ['quantity' => -1])->assertStatus(404);
        $this->withSession(['storefront.guest' => $subject]);
        $post("carts/$cart/quantity", ['expectedVersion' => 1, 'variantId' => 'v1', 'quantity' => 1])
            ->assertStatus(200)->assertJsonPath('version', 2);
        $post("carts/$cart/quantity", ['expectedVersion' => 1, 'variantId' => 'v1', 'quantity' => 1])
            ->assertStatus(409)->assertJsonPath('error', 'cart_changed');
        $post("carts/$cart/pickup", ['expectedVersion' => 2, 'pickupRef' => ['provider'=>'local', 'code'=>'p1']])
            ->assertStatus(200)->assertJsonPath('version', 3);
        $offer = $post("carts/$cart/quotes", ['expectedVersion' => 3])->assertStatus(201)->json();
        self::assertSame(900, strtotime($offer['expiresAt']) - strtotime($offer['issuedAt']));
        self::assertSame(Fingerprint::of($offer['terms']), $offer['termsHash']);
        self::assertSame(1, $this->available($refs));
        self::assertSame('v1', $offer['terms']['lines'][0]['alias']);
        self::assertSame('p1', $offer['terms']['delivery']['pickupPoint']['code']);
        self::assertSame('129900', $offer['total']['minor']);
        $body = array_intersect_key($offer, array_flip(['cartId', 'cartVersion', 'offerId', 'termsHash']));
        $body['expectedTotal'] = $offer['total'];
        $key = (string) Str::uuid();
        $post('orders', $body + ['sellerId' => 'foreign'])->assertStatus(422);
        config(['storefront.salesOpen' => false]);
        $post('orders', $body, $key)->assertStatus(403)->assertJsonPath('error', 'store_restricted');
        config(['storefront.salesOpen' => true]);
        $placed = $post('orders', $body, $key)->assertStatus(201)->json();
        self::assertSame(0, $this->available($refs));
        self::assertTrue($placed['testMode']);
        self::assertEquals($refs, $this->install());
        self::assertSame(0, $this->available($refs));
        self::assertSame(1, DB::table('cmz_stock_movements')->where('delta', 1)->count());
        $this->getJson('https://a.test/api/v1/offers')->assertStatus(200)->assertJsonPath('items.0.available', false);
        config(['storefront.salesOpen' => false]);
        $post('carts', [])->assertStatus(403);
        $post('orders', $body, $key)->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true')->assertExactJson($placed);
        $path = 'https://a.test/api/v1/orders/'.$placed['orderId'];
        $this->get($path)->assertStatus(200)->assertJsonPath('current.order', 'placed')->assertDontSee('execution_refs');
        self::assertNull(DB::table('cmz_orders')->value('payment_due_at'));
        $this->withSession(['storefront.guest' => bin2hex(random_bytes(32))]);
        $post('orders', $body, $key)->assertStatus(404);
        $this->get($path)->assertStatus(404);
        self::assertSame(1, DB::table('cmz_orders')->count());
        $this->evidence('api.json', json_encode($placed, JSON_THROW_ON_ERROR));
        $this->assertCleanScopeTickets();
    }

    public function testBrowser(): void
    {
        $refs = $this->install();
        $page = $this->get('https://a.test/shop')->assertStatus(200);
        foreach (['carts', 'quantity', 'pickup', 'quotes', 'orders'] as $action) {
            $form = \Dom\HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('form');
            self::assertNotNull($form);
            $path = $form->getAttribute('action');
            self::assertStringEndsWith('/'.$action, $path);
            $body = [];
            foreach ($form->querySelectorAll('input') as $input) {
                $body[] = urlencode($input->getAttribute('name')).'='.urlencode($input->getAttribute('value'));
            }
            parse_str(implode('&', $body), $data);
            self::assertNotEmpty($data['_token']);
            $page = $this->post('https://a.test'.$path, $data)->assertStatus($action === 'orders' ? 303 : 200);
        }
        $this->get($page->headers->get('Location'))->assertStatus(200)->assertSee('Заказ принят')
            ->assertSee('1 299,00 ₽')->assertSee('Проезд Макетов, 1')->assertSee('Кружка');
        self::assertSame(0, $this->available($refs));
        $this->get('https://a.test/admin/orders')->assertStatus(403);
        $this->sessionAs($this->editorA);
        $this->get('https://a.test/admin/orders')->assertStatus(403);
        $this->sessionAs($this->adminA);
        $panel = $this->get('https://a.test/admin/orders')->assertStatus(200)->assertSee('Тестовая покупка')
            ->assertSee('1 299,00 ₽')->assertSee('Проезд Макетов, 1')->assertSee('placed · unpaid · unfulfilled');
        $this->evidence('panel.html', $panel->getContent());
        $this->assertCleanScopeTickets();
    }

    public function testCurrentOffer(): void
    {
        $refs = $this->install();
        $this->app->instance(OfferSource::class, new class implements OfferSource {
            public function select(SiteScope $scope, Viewer $viewer, OfferSelection $selection): array
            {
                return ['hidden', 'v1', 'v1'];
            }
        });
        $result = $this->asGuestA(fn () => app(ListOffers::class)->handle(
            $this->siteA, Viewer::guest(), new OfferSelection(['v1'])));
        $expected = ['variantId' => 'v1', 'title' => 'Кружка', 'price' => ['minor' => '129900', 'currency' => 'RUB'], 'available' => true];
        self::assertCount(1, $result->items);
        self::assertSame($expected, get_object_vars($result->items[0]));
        $this->getJson('https://a.test/api/v1/offers?ids=v1')->assertStatus(200)->assertExactJson(['items' => [$expected]]);
        $page = new PageBody(null, 'delivery',
            ['title' => 'Выдача', 'index' => true], ['main' => new Slot('main', [
                new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Самовывоз', 'text' => 'Вход со двора.']),
                new Placement('front-7', 'store.offer-grid', 1, 'compact', null, ['limit' => 8]),
            ])]);
        // Rebuild the J5 source through the owners, keeping the historical snapshots read-only.
        for ($i = 1; $i <= 9; ++$i) {
            $rev = $this->sealDocument('delivery', NodeKind::Page, $page);
        }
        $this->asPublisherA(function () use ($rev) {
            $viewer = Viewer::authenticated($this->siteA);
            for ($g = 1; $g <= 43; ++$g) {
                $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer,
                    new ChangeSet($g === 1 ? null : $g - 1, ['delivery' => ['ru' => min($g, $rev->revision)]]));
                app(Publish::class)->handle($this->siteA, $viewer, PublishInput::fromCandidate($candidate, 't15-delivery-'.$g));
            }
        });
        $studio = $this->compileBlockRegistry('b1-studio-1', $this->workDir.'/studio');
        app(\FlexCMS\Publication\Internal\ReleaseStore::class)->register($studio);
        $this->app->instance(\FlexCMS\Render\Data\BlockRegistry::class, $studio);
        $pageUrl = 'https://a.test/api/v1/page?path=%2Fdelivery';
        $page = $this->get($pageUrl)->assertStatus(200)->json();
        self::assertSame(['g43', 'r9', 'front-7', 8], [$page['generation'], $page['revision'], $page['blocks'][1]['instance'], $page['blocks'][1]['data']['limit']]);
        self::assertSame($expected, $page['entities']['offer:v1']);
        self::assertSame('129900', (new NMinusOne())->read($page)[1]['minor']);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertSee('Кружка')->assertSee('1 299,00 ₽')
            ->assertSee('data-available="true"', false)->assertSee('data-variant-id="v1"', false)->assertSee('data-currency="RUB"', false);
        $this->evidence('page.json', json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->evidence('g43-refs.json', json_encode($refs, JSON_THROW_ON_ERROR));
        DB::beginTransaction();
        try {
            Pricing::prices()->set(new SetPrice(new PriceListId($refs->priceList), $refs->sellable(), Money::ofMinor(130000, 'RUB')));
            $this->get($pageUrl)->assertStatus(200)->assertJsonPath('entities.offer:v1.price.minor', '130000');
            $this->get('https://a.test/shop')->assertStatus(200)->assertSee('1 300,00 ₽')->assertDontSee('1 299,00 ₽');
        } finally {
            DB::rollBack();
        }
        $this->get($pageUrl)->assertStatus(200)->assertJsonPath('entities.offer:v1.price.minor', '129900');
        $this->assertCleanScopeTickets();
    }
}
