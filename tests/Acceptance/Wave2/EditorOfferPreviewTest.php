<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\Products\Data\UpdateProduct;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Money;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Pricing\Prices\Data\SetPrice;
use CoreX\Access\Roles\RoleAdministration;
use Dom\HTMLDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Data\OfferSelection;
use FlexStore\Storefront\Queries\ListOffers;
use FlexStore\Storefront\Tests\SeedsStorefront;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';
require_once dirname(__DIR__, 3).'/packages/storefront/tests/SeedsStorefront.php';

final class EditorOfferPreviewTest extends PublicationTestCase
{
    use SeedsStorefront;

    private function installStore(): ?DemoRefs
    {
        if ($this->profile !== 'store') {
            self::assertFalse(app()->bound('store.offer-grid.preview'));
            self::assertFalse(class_exists(ListOffers::class));

            return null;
        }

        return $this->installDemo();
    }

    private function seedPage(bool $publish = false): void
    {
        $placements = [new Placement('intro-2', 'core.text-media', 1, 'default', null,
            ['heading' => 'Published delivery', 'text' => 'Synthetic delivery.'])];
        if ($this->profile === 'store') {
            $placements[] = new Placement('front-7', 'store.offer-grid', 1, 'default', null, ['limit' => 1]);
            $placements[] = new Placement('front-8', 'store.offer-grid', 1, 'compact', null, ['limit' => 8]);
        }
        $rev = $this->sealDocument('delivery', NodeKind::Page, new PageBody(null, 'delivery',
            ['title' => 'Delivery', 'index' => true], ['main' => new Slot('main', $placements)]));
        if ($publish) {
            $this->asPublisherA(function () use ($rev): void {
                $viewer = Viewer::authenticated($this->siteA);
                $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer,
                    new ChangeSet(null, ['delivery' => ['ru' => $rev->revision]]));
                app(Publish::class)->handle($this->siteA, $viewer,
                    PublishInput::fromCandidate($candidate, 't24-publish'));
            });
        }
    }

    /** Dispatch the actual registered Content HTTP routes with their real security gate. */
    private function contentHttp(string $method, string $url, array|string $body = [], string $session = 'editor-1'): TestResponse
    {
        $cookieName = (string) config('session.cookie');
        $encrypter = app('encrypter');
        $cookie = $encrypter->encrypt(
            CookieValuePrefix::create($cookieName, $encrypter->getKey()).hash('sha1', $session), false,
        );
        $request = Request::create($url, $method, [], [$cookieName => $cookie], [], ['CONTENT_TYPE' => 'application/json'],
            is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
        $previous = request();
        app()->instance('request', $request);
        try {
            return TestResponse::fromBaseResponse((clone app('router'))->dispatch($request));
        } finally {
            app()->instance('request', $previous);
        }
    }

    private function issue(int $version = 1): string
    {
        auth()->guard()->setUser($this->editorA);

        return $this->contentHttp('POST', 'https://a.test/admin/content/preview/delivery',
            ['version' => $version, 'theme' => 'agency', 'siteAlias' => 's1'])
            ->assertStatus(200)->assertHeader('Cache-Control', 'no-store, private')->json('token');
    }

    private function redeem(string $token): string
    {
        return $this->contentHttp('GET', 'https://a.test/preview/'.$token)->assertStatus(200)
            ->assertHeader('Cache-Control', 'no-store, private')->getContent();
    }

    private function assertGridTargets(string $token, string $html, array $instances): void
    {
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $grids = $dom->querySelectorAll('body > div');
        self::assertCount(count($instances), $grids);
        foreach ($instances as $index => $instance) {
            $this->contentHttp('POST', 'https://a.test/admin/content/preview/select',
                ['ticket' => $token, 'marker' => $grids[$index]->getAttribute('data-flex-ref')])
                ->assertStatus(200)->assertJsonPath('instance', $instance)
                ->assertJsonPath('fieldId', $instance === 'intro-2' ? 'heading' : 'limit')
                ->assertJsonPath('editable', true);
            if ($instance !== 'intro-2') {
                // W1 exposes exactly one trusted alias, v1, at both valid limits 1 and 8.
                self::assertCount(1, $grids[$index]->querySelectorAll('article'));
            }
        }
    }

    public function test_authorized_http_preview_selection_reorder_and_public_revision(): void
    {
        $this->installStore();
        $this->seedPage(publish: true);
        $before = $this->dbSnapshot();
        $reads = 0;
        DB::listen(static function ($event) use (&$reads): void {
            if (str_contains($event->sql, 'from "dlv_steps"')) {
                $reads++;
            }
        });
        $token = $this->issue();
        self::assertSame($this->profile === 'store' ? 1 : 0, $reads, 'One offer read for the entire preview');
        $this->contentHttp('GET', 'https://a.test/preview/'.$token, [], 'foreign-session')->assertStatus(403);
        $html = $this->redeem($token);
        $this->contentHttp('GET', 'https://a.test/preview/'.$token)->assertStatus(410);
        $order = $this->profile === 'store' ? ['intro-2', 'front-7', 'front-8'] : ['intro-2'];
        $this->assertGridTargets($token, $html, $order);
        if ($this->profile === 'store') {
            self::assertStringContainsString('Кружка', $html);
            self::assertStringContainsString('1 299,00 ₽', $html);
            self::assertSame(2, substr_count($html, 'data-available="true"'));
            self::assertSame(0, DB::table('cmz_carts')->count());
        }
        self::assertSame($before, $this->dbSnapshot(), 'Preview and selection leave publication and content unchanged');

        $newOrder = array_reverse($order);
        $this->asEditorA(fn () => app(SaveDraft::class)->handle($this->siteA, Viewer::authenticated($this->siteA),
            new DraftPatch('delivery', 'ru', 1, $this->registry->releaseId, 't24-reorder', [
                ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => 'Draft delivery'],
                ['op' => 'reorder', 'slot' => 'main', 'order' => $newOrder],
            ])));
        $next = $this->issue(2);
        $this->contentHttp('POST', 'https://a.test/admin/content/preview/select',
            ['ticket' => $token, 'marker' => 'old-marker'])->assertStatus(409);
        $this->assertGridTargets($next, $this->redeem($next), $newOrder);
        auth()->guard()->forgetUser();
        $public = $this->get('https://a.test/delivery')->assertStatus(200)->assertSee('Published delivery')
            ->assertDontSee('Draft delivery')->assertDontSee('data-flex-ref')->assertDontSee($token)->assertDontSee($next);
        self::assertNotSame('', $public->getContent());
        $this->assertCleanScopeTickets();
    }

    public function test_preview_authorization_before_payload_and_direct_reader_guards(): void
    {
        $this->installStore();
        $this->seedPage();
        $token = $this->issue();
        $before = $this->dbSnapshot();
        if ($this->profile === 'store') {
            $this->asEditorA(function (): void {
                $viewer = Viewer::authenticated($this->siteA);
                $items = app(ListOffers::class)->forPreview($this->siteA, $viewer);
                self::assertSame(['variantId', 'title', 'price', 'available'], array_keys(get_object_vars($items[0])));
                self::assertSame('v1', $items[0]->variantId);
                foreach ([
                    fn () => app(ListOffers::class)->handle($this->siteA, $viewer, new OfferSelection(['v1'])),
                    fn () => app(CartAccess::class)->subject($this->siteA, $viewer),
                ] as $call) {
                    try {
                        $call();
                        self::fail('Guest-only contract accepted an editor');
                    } catch (Denied) {
                        self::assertTrue(true);
                    }
                }
                foreach ([[$this->siteA, Viewer::guest()], [$this->siteB, $viewer]] as [$scope, $wrongViewer]) {
                    try {
                        app(ListOffers::class)->forPreview($scope, $wrongViewer);
                        self::fail('Reader accepted a mismatched bound scope or viewer');
                    } catch (Denied $e) {
                        self::assertSame(404, $e->getCode());
                    }
                }
                DB::beginTransaction();
                try {
                    DB::table('sit_users')->where($this->siteA->key()->columns())
                        ->where('subject_id', $this->editorA->principalId())->increment('version');
                    try {
                        app(ListOffers::class)->forPreview($this->siteA, $viewer);
                        self::fail('Reader accepted a stale authenticated member');
                    } catch (Denied) {
                        self::assertTrue(true);
                    }
                } finally {
                    DB::rollBack();
                }
            });
            $this->asGuestA(function (): void {
                try {
                    app(ListOffers::class)->forPreview($this->siteA, Viewer::guest());
                    self::fail('Guest accepted by editorial reader');
                } catch (Denied $e) {
                    self::assertSame(403, $e->getCode());
                }
                self::assertCount(1, app(ListOffers::class)->handle($this->siteA, Viewer::guest(), new OfferSelection(['v1']))->items);
            });
        }
        $malformed = '{"version":1,"version":2,"secret":"CANARY-T24"}';
        auth()->guard()->forgetUser();
        $this->contentHttp('POST', 'https://foreign.test/admin/content/preview/delivery', $malformed)->assertStatus(404);
        $this->contentHttp('POST', 'https://a.test/admin/content/preview/delivery', $malformed)->assertStatus(401);
        auth()->guard()->setUser($this->editorA);
        $this->contentHttp('POST', 'https://b.test/admin/content/preview/delivery', $malformed)->assertStatus(403);
        $this->contentHttp('POST', 'https://a.test/admin/content/preview/select',
            ['ticket' => $token, 'marker' => 'forged'], 'foreign-session')->assertStatus(403);
        self::assertSame($before, $this->dbSnapshot());

        config(['database.connections.t24_revoker' => config('database.connections.pgsql')]);
        $mainPid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::setDefaultConnection('t24_revoker');
        try {
            self::assertNotSame($mainPid, DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
            DB::transaction(fn () => app(RoleAdministration::class)->unassign($this->editorRoleId, $this->editorA));
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('t24_revoker');
        }
        $this->contentHttp('POST', 'https://a.test/admin/content/preview/delivery', $malformed)
            ->assertStatus(403)->assertDontSee('CANARY-T24');
        $this->contentHttp('GET', 'https://a.test/preview/'.$token)->assertStatus(403);
        if ($this->profile === 'store') {
            $this->asEditorA(function (): void {
                try {
                    app(ListOffers::class)->forPreview($this->siteA, Viewer::authenticated($this->siteA));
                    self::fail('Revoked role accepted by direct reader');
                } catch (Denied $e) {
                    self::assertSame(403, $e->getCode());
                }
            });
            self::assertSame(0, DB::table('cmz_carts')->count());
        }
        $this->assertCleanScopeTickets();
    }

    public function test_live_price_rollback_and_last_unit_sale_without_publication(): void
    {
        $refs = $this->installStore();
        $this->seedPage(publish: true);
        $head = DB::table('pub_heads')->get()->toJson();
        if ($refs === null) {
            // CMS needs no store reader, even across a real rolled back draft edit.
            try {
                DB::transaction(function (): void {
                    $this->asEditorA(fn () => app(SaveDraft::class)->handle($this->siteA, Viewer::authenticated($this->siteA),
                        new DraftPatch('delivery', 'ru', 1, $this->registry->releaseId, 't24-rollback', [
                            ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => 'Rolled back'],
                        ])));
                    throw new \RuntimeException('t24-rollback');
                });
            } catch (\RuntimeException $e) {
                self::assertSame('t24-rollback', $e->getMessage());
            }
            self::assertStringContainsString('Published delivery', $this->redeem($this->issue()));
            $this->assertCleanScopeTickets();

            return;
        }
        DB::beginTransaction();
        try {
            Pricing::prices()->set(new SetPrice(new PriceListId($refs->priceList), $refs->sellable(), Money::ofMinor(130000, 'RUB')));
            self::assertStringContainsString('1 300,00 ₽', $this->redeem($this->issue()));
        } finally {
            DB::rollBack();
        }
        self::assertStringContainsString('1 299,00 ₽', $this->redeem($this->issue()));
        Catalog::products()->update(new UpdateProduct(new ProductId($refs->product),
            name: LocalizedText::of('ru', 'Новая кружка')));
        Pricing::prices()->set(new SetPrice(new PriceListId($refs->priceList), $refs->sellable(), Money::ofMinor(130100, 'RUB')));
        $changed = $this->redeem($this->issue());
        self::assertStringContainsString('1 301,00 ₽', $changed);
        self::assertStringContainsString('Новая кружка', $changed);
        self::assertSame(0, DB::table('cmz_carts')->count());
        auth()->guard()->forgetUser();
        $guest = $this->get('https://a.test/api/v1/offers')->assertStatus(200);
        $csrf = $guest->headers->get('X-CSRF-Token');
        $post = fn (string $path, array $data) => $this->withCredentials()->json('POST',
            'https://a.test/api/v1/'.$path, $data, ['X-CSRF-Token' => $csrf, 'Idempotency-Key' => (string) Str::uuid()], JSON_FORCE_OBJECT);
        $cart = $post('carts', [])->assertStatus(201)->json('id');
        $post("carts/$cart/quantity", ['expectedVersion' => 1, 'variantId' => 'v1', 'quantity' => 1])->assertStatus(200);
        $post("carts/$cart/pickup", ['expectedVersion' => 2, 'pickupRef' => ['provider' => 'local', 'code' => 'p1']])->assertStatus(200);
        $offer = $post("carts/$cart/quotes", ['expectedVersion' => 3])->assertStatus(201)->json();
        $post('orders', array_intersect_key($offer, array_flip(['cartId', 'cartVersion', 'offerId', 'termsHash']))
            + ['expectedTotal' => $offer['total']])->assertStatus(201)->assertJsonPath('testMode', true);
        $after = $this->redeem($this->issue());
        self::assertSame(2, substr_count($after, 'data-available="false"'));
        self::assertStringContainsString('1 301,00 ₽', $after);
        self::assertSame($head, DB::table('pub_heads')->get()->toJson());
        self::assertSame(1, DB::table('cmz_carts')->count(), 'Only the explicit guest purchase creates a cart');
        $this->assertCleanScopeTickets();
    }
}
