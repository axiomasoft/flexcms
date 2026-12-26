<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Listings\Data\UnpublishProduct;
use Commerz\Facades\Commerz;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\StoreId;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\WorkScopeRunner;
use Dom\HTMLDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Preview\DraftVersion;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\ManageCatalog;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Data\OfferSelection;
use FlexStore\Storefront\Queries\ListOffers;
use FlexStore\Storefront\Tests\SeedsStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';
require_once dirname(__DIR__, 3).'/packages/storefront/tests/SeedsStorefront.php';

final class OfferVariantsTest extends PublicationTestCase
{
    use SeedsStorefront;

    private const string API = 'https://a.test/api/v1/';

    private DemoRefs $refs;

    private string $csrf;

    private function pair(string $secondPrice = '19000'): void
    {
        $this->refs = $this->installDemo();
        $this->asAdminA(fn ($scope) => DB::transaction(fn () => app(WorkScopeRunner::class)->run($scope, function () {
            $roles = app(RoleAdministration::class);
            $role = $roles->create('catalog-manager', 'Catalog manager');
            $roles->setScope($role, SitesModule::NODE, 'catalog', Scope::Account);
            $roles->assign($role, $this->adminA);
        })));
        $this->catalog(['action' => 'create', 'name' => 'Чайная пара', 'handle' => 'tea',
            'sku_a' => 'TEA-01', 'price_a' => '15000', 'stock_a' => '4',
            'sku_b' => 'TEA-02', 'price_b' => $secondPrice, 'stock_b' => '1']);
        $this->csrf = $this->get(self::API.'offers')->assertStatus(200)->headers->get('X-CSRF-Token');
    }

    private function catalog(array $input): void
    {
        $this->asAdminA(fn () => app(ManageCatalog::class)->submit($this->siteA,
            fn () => $input + ['key' => (string) Str::uuid()]));
        auth()->guard()->forgetUser();
    }

    private function send(string $path, array $data, ?string $key = null): TestResponse
    {
        return $this->withCredentials()->json('POST', self::API.$path, $data, [
            'X-CSRF-Token' => $this->csrf, 'Idempotency-Key' => $key ?? (string) Str::uuid(),
        ], JSON_FORCE_OBJECT);
    }

    private function quantity(string $cart, int $version, string $alias, int $quantity = 1): TestResponse
    {
        return $this->send("carts/$cart/quantity", [
            'expectedVersion' => $version, 'variantId' => $alias, 'quantity' => $quantity,
        ]);
    }

    private function quote(string $alias): array
    {
        $cart = $this->send('carts', [])->assertStatus(201)->json('id');
        $this->quantity($cart, 1, $alias)->assertStatus(200)->assertJsonPath('version', 2);
        $this->send("carts/$cart/pickup", ['expectedVersion' => 2, 'pickupRef' => ['provider' => 'local', 'code' => 'p1']])
            ->assertStatus(200)->assertJsonPath('version', 3);

        return $this->send("carts/$cart/quotes", ['expectedVersion' => 3])->assertStatus(201)
            ->assertJsonPath('terms.lines.0.alias', $alias)->json();
    }

    private function confirmation(array $quote): array
    {
        return array_intersect_key($quote, array_flip(['cartId', 'cartVersion', 'offerId', 'termsHash']))
            + ['expectedTotal' => $quote['total']];
    }

    private function stock(): array
    {
        return array_map(function ($sku) {
            $item = Inventory::items()->findBySku($sku);
            $level = Inventory::stock()->level($item->id, new LocationId($this->refs->location));

            return [$level->available, $level->reserved];
        }, ['TEA-01', 'TEA-02']);
    }

    public function test_grid_preview_and_browser_keep_selection_in_one_batch(): void
    {
        $this->pair();
        $ids = ['v1', 'tea-a', 'tea-b'];
        $items = $this->get(self::API.'offers')->assertStatus(200)->json('items');
        self::assertSame($ids, array_column($items, 'variantId'));
        self::assertSame(['129900', '15000', '19000'], array_column(array_column($items, 'price'), 'minor'));
        self::assertSame(['RUB', 'RUB', 'RUB'], array_column(array_column($items, 'price'), 'currency'));
        $this->get(self::API.'offers?ids=tea-b,tea-a,tea-b')->assertStatus(200)
            ->assertJsonCount(2, 'items')->assertJsonPath('items.0.price.minor', '19000')
            ->assertJsonPath('items.1.variantId', 'tea-a');
        $this->get(self::API.'offers?ids='.implode(',', array_fill(0, 25, 'v1')))->assertStatus(422);
        $this->sealDocument('delivery', NodeKind::Page, new PageBody(null, 'delivery',
            ['title' => 'Самовывоз', 'index' => true], ['main' => new Slot('main', [
                new Placement('front-7', 'store.offer-grid', 1, 'default', null, ['limit' => 8]),
                new Placement('front-8', 'store.offer-grid', 1, 'compact', null, ['limit' => 8]),
            ])]));
        $preview = $this->asEditorA(function () {
            $viewer = Viewer::authenticated($this->siteA);
            $issuer = app(IssuePreview::class);
            $ticket = $issuer->handle($this->siteA, $viewer, new DraftVersion('delivery', 'ru', 1, 'agency', 's1'), 'editor');

            return $issuer->redeemHtml($this->siteA, $viewer, $ticket->token, 'editor')['html'];
        });
        foreach (['tea-a', 'tea-b'] as $alias) {
            self::assertSame(2, substr_count($preview, 'data-variant-id="'.$alias.'"'));
            self::assertSame(2, substr_count($preview, '/shop?ids='.$alias));
        }
        $page = $this->asGuestA(fn () => app('store.offer-grid')->forPage($this->siteA, Viewer::guest()));
        self::assertSame($items, array_map(get_object_vars(...), $page));

        $reads = 0;
        DB::listen(static function ($event) use (&$reads) {
            if (str_contains($event->sql, 'cmz_') || str_contains($event->sql, 'str_catalog_links')) {
                $reads++;
            }
        });
        $counts = [];
        foreach ([['tea-b'], ['tea-b', 'tea-a'], array_merge(...array_fill(0, 12, ['tea-b', 'tea-a']))] as $selection) {
            $reads = 0;
            $list = $this->asGuestA(fn () => app(ListOffers::class)->handle(
                $this->siteA, Viewer::guest(), new OfferSelection($selection)));
            self::assertSame(array_values(array_unique($selection)), array_column($list->items, 'variantId'));
            $counts[] = $reads;
        }
        self::assertGreaterThan(0, $counts[0]);
        self::assertSame([$counts[0], $counts[0], $counts[0]], $counts);
        fwrite(STDERR, 'T41 queries (1,2,24) '.implode(',', $counts)."\n");

        $html = $this->get('https://a.test/shop')->assertStatus(200)
            ->assertSeeInOrder(['data-variant-id="tea-a"', 'data-variant-id="tea-b"'], false)->getContent();
        $selector = 'article[data-variant-id="tea-b"] form';
        foreach (['carts', 'quantity', 'pickup', 'quotes'] as $step) {
            $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
            self::assertNotNull($form);
            $path = $form->getAttribute('action');
            self::assertStringEndsWith('/'.$step, $path);
            $fields = [];
            foreach ($form->querySelectorAll('input') as $input) {
                $fields[] = urlencode($input->getAttribute('name')).'='.urlencode($input->getAttribute('value'));
            }
            parse_str(implode('&', $fields), $body);
            $html = $this->post('https://a.test'.$path, $body)->assertStatus(200)->getContent();
            $selector = 'form';
        }
        self::assertStringContainsString('tea-b', $html);
        self::assertStringNotContainsString('tea-a', $html);
        $this->assertCleanScopeTickets();
    }

    public function test_reservation_rollback_withdrawal_and_accepted_replay(): void
    {
        $this->pair();
        $quote = $this->quote('tea-b');
        self::assertSame('TEA-02', $quote['terms']['lines'][0]['sku']);
        $body = $this->confirmation($quote);
        $key = (string) Str::uuid();
        $before = $this->assertCleanScopeTickets();
        $reserved = false;
        DB::listen(static function ($query) use (&$reserved) {
            if (str_contains($query->sql, 'insert into "cmz_stock_reservation_lines"')) {
                $reserved = $query->connection->getPdo()->inTransaction();
            }
        });
        config(['storefront.salesOpen' => false]);
        $this->send('orders', $body, $key)->assertStatus(403)->assertJsonPath('error', 'store_restricted');
        self::assertTrue($reserved);
        self::assertSame([...$before, 'rolled-back'], $this->assertCleanScopeTickets());
        self::assertSame([], $this->readInFreshConnection('cmz_stock_reservation_lines')['rows']);
        self::assertSame([[4, 0], [1, 0]], $this->stock());
        self::assertSame(0, DB::table('cmz_orders')->count());
        config(['storefront.salesOpen' => true]);
        $placed = $this->send('orders', $body, $key)->assertStatus(201)->assertJsonPath('testMode', true)->json();
        $id = new OrderId($placed['orderId']);
        $accepted = Sales::confirmedCheckout()->acceptedForOrder($id);
        self::assertNotNull($accepted);
        self::assertSame($quote['termsHash'], $accepted->termsHash);
        self::assertEquals($quote['terms']['lines'], $accepted->terms['lines']);
        $line = Sales::orders()->find($id)->lines[0];
        self::assertEquals(Catalog::variants()->findBySku('TEA-02')->sellable, $line->sellable);
        $snapshot = $accepted->terms['lines'][0];
        self::assertSame('tea-b', $snapshot['alias']);
        self::assertSame($line->sku, $snapshot['sku']);
        self::assertSame($line->quantity, $snapshot['quantity']);
        $committed = $this->readInFreshConnection('cmz_stock_reservation_lines')['rows'];
        self::assertCount(1, $committed);
        self::assertSame((string) $line->sellable, $committed[0]['sellable_ref']);
        self::assertSame(Inventory::items()->findBySku('TEA-02')->id->value, $committed[0]['stock_item_id']);
        self::assertSame($line->quantity, $committed[0]['units']);
        self::assertSame([[4, 0], [0, 1]], $this->stock());
        $this->get(self::API.'offers?ids=tea-b')->assertStatus(200)->assertJsonPath('items.0.available', false);
        $this->catalog(['action' => 'withdraw', 'alias' => 'tea-b']);
        $this->get(self::API.'offers?ids=tea-b,tea-a')->assertStatus(200)->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.variantId', 'tea-a');
        $cart = $this->send('carts', [])->assertStatus(201)->json('id');
        $this->quantity($cart, 1, 'tea-b')->assertStatus(409);

        $recalculated = [];
        DB::listen(static function ($query) use (&$recalculated) {
            if (preg_match('/cmz_(variants|listings|prices|stock_levels)/', $query->sql)) {
                $recalculated[] = $query->sql;
            }
        });
        $this->send('orders', $body, $key)->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true')
            ->assertExactJson($placed);
        $this->get(self::API.'orders/'.$id->value)->assertStatus(200)->assertJsonPath('terms.lines.0.alias', 'tea-b')
            ->assertJsonPath('terms.lines.0.unitPriceMinor', '19000');
        self::assertEquals($accepted, Sales::confirmedCheckout()->acceptedForOrder($id));
        self::assertSame([], $recalculated);
        self::assertSame($committed, $this->readInFreshConnection('cmz_stock_reservation_lines')['rows']);
        self::assertSame(1, DB::table('cmz_orders')->count());
        self::assertSame([[4, 0], [0, 1]], $this->stock());
        $this->assertCleanScopeTickets();
    }

    public function test_equal_price_swap_and_foreign_channel(): void
    {
        $this->pair('15000');
        $first = $this->quote('tea-a');
        $cart = $first['cartId'];
        $this->quantity($cart, 3, 'tea-a', 0)->assertStatus(200)->assertJsonPath('version', 4);
        $this->quantity($cart, 4, 'tea-b')->assertStatus(200)->assertJsonPath('version', 5);
        $second = $this->send("carts/$cart/quotes", ['expectedVersion' => 5])->assertStatus(201)
            ->assertJsonPath('terms.lines.0.alias', 'tea-b')->json();
        self::assertSame($first['total'], $second['total']);
        self::assertNotSame($first['termsHash'], $second['termsHash']);
        $this->send('orders', $this->confirmation($first))->assertStatus(409)->assertJsonPath('error', 'cart_changed');
        self::assertSame([[4, 0], [1, 0]], $this->stock());

        $this->asAdminA(fn ($scope) => app(Transactions::class)->run(fn () => app(WorkScopeRunner::class)->run($scope, function () {
            app(SaleTermsGuard::class)->exclusive();
            $context = $this->refs->context();
            $product = Catalog::variants()->findBySku('TEA-02')->product;
            $other = Commerz::channels()->create(new CreateChannel(new StoreId($this->refs->store),
                'other', 'Другой канал', [$context->currency], ['ru']))->id;
            Catalog::listings()->publish(new PublishProduct($product, $other));
            Catalog::listings()->unpublish(new UnpublishProduct($product, $context->channel));
        })));
        auth()->guard()->forgetUser();
        $this->get(self::API.'offers?ids=hidden,tea-b,v1,tea-a')->assertStatus(200)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.variantId', 'v1')->assertDontSee('tea-');
        $this->get('https://a.test/shop')->assertStatus(200)->assertDontSee('tea-b');
        $this->postJson('https://b.test/api/v1/carts/'.$cart.'/quantity', ['variantId' => []])->assertStatus(404);
        $this->quantity($cart, 5, 'hidden')->assertStatus(422);
        $this->quantity($cart, 5, 'tea-b', 2)->assertStatus(409);
        $this->send("carts/$cart/quotes", ['expectedVersion' => 5])->assertStatus(409);
        $this->send('orders', $this->confirmation($second))->assertStatus(409);
        self::assertSame(5, Sales::carts()->find(new CartId($cart))->version);
        self::assertSame(0, DB::table('cmz_orders')->count());
        self::assertSame([[4, 0], [1, 0]], $this->stock());
        $this->assertCleanScopeTickets();
    }
}
