<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\CurrentHost;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\CreateMenu;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Delivery\Recovery\RestrictionJournal;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Internal\PointChange;
use Studio\Pickup\Internal\PointRows;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\PreviousClient\Clients\NMinusOne;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';
require_once dirname(__DIR__, 2).'/PreviousClient/Clients/NMinusOne.php';

final class PanelPublicationTest extends PublicationTestCase
{
    private const PANEL = 'https://a.test/admin/publication';

    protected function publicationProviders(): array
    {
        require_once dirname(__DIR__, 3).'/app/Bridge/Boot/CurrentHost.php';

        return CurrentHost::PROVIDERS;
    }

    protected function contentManifest(): ModuleManifest
    {
        return (new ContentModule)->manifest();
    }

    protected function configureRestrictionJournal(): void
    {
        $directory = $this->workDir.'/operator-c10';
        mkdir($directory, 0700);
        $secret = bin2hex(random_bytes(32));
        (new RestrictionJournal($directory, $secret))->seedBase(
            self::INSTALL, $this->siteA->physical->restoreEpoch, 0, str_repeat('0', 64));
        config(['media_restrictions' => ['installation_id' => self::INSTALL, 'directory' => $directory, 'secret' => $secret]]);
    }

    private function loginPublisher(): void
    {
        $this->post('https://a.test/admin/login', ['login_key' => 'publisher', 'password' => 'cred-p'])
            ->assertStatus(302)->assertRedirect('/admin');
        $this->withCookie(config('session.cookie'), $this->app['session']->getId());
    }

    private function token(TestResponse $review): string
    {
        $review->assertStatus(200)->assertSee('Подтвердить выпуск')->assertDontSee('impactRef')->assertDontSee('manifestRef');
        self::assertSame(1, preg_match('/name="confirm" value="([a-zA-Z0-9+\/=]+)"/', $review->getContent(), $match));

        return $match[1];
    }

    private function assertActiveGeneration(?int $expected): void
    {
        $rows = app(GenerationRows::class);
        self::assertSame($expected, $rows->head($this->siteA)->generation);
        self::assertCount($expected ?? 0, $rows->listGenerations($this->siteA));
        $this->assertCleanScopeTickets();
    }

    private function confirm(string $token, int $number): void
    {
        $this->post(self::PANEL, ['confirm' => $token])->assertStatus(200)->assertSee("Выпуск g$number подтверждён");
        $this->assertActiveGeneration($number);
    }

    private function withdrawal(string $id, string $locale): string
    {
        $rows = app(GenerationRows::class);
        $revision = $rows->load($this->siteA, $rows->head($this->siteA))->nodes[$id][$locale];
        $value = "$id:$locale:$revision";
        $this->get(self::PANEL)->assertStatus(200)->assertSee('name="withdraw[]" value="'.$value.'"', false);

        return $value;
    }

    public function test_admission_and_real_confirmation_are_separate_from_the_content_gate(): void
    {
        $bad = ['base' => 'g0', 'theme' => ['invalid']];
        $this->post('https://unknown.test/admin/publication', $bad)->assertStatus(404);
        $this->post(self::PANEL, $bad)->assertStatus(401);
        $this->sessionAs($this->editorB);
        $this->post(self::PANEL, $bad)->assertStatus(401);
        $this->sessionAs($this->editorA);
        $this->post(self::PANEL, $bad)->assertStatus(403);
        $this->loginPublisher();
        $this->get('https://a.test/admin')->assertStatus(200)->assertSee('href="/admin/publication"', false);
        $id = $this->withCredentials()->postJson('https://a.test/admin/content/pages', [
            'operationKey' => 'landing', 'title' => 'Старт', 'slug' => 'home', 'index' => true,
        ])->assertStatus(201)->json('nodeId');
        $this->post(self::PANEL, $bad)->assertStatus(422);
        $this->post('https://a.test/admin/content/publish/'.$id)->assertStatus(202)->assertJsonPath('status', 'delegated_to_publication');
        $this->get(self::PANEL)->assertStatus(200)->assertSee('data-admin-shell', false)->assertSee($id.':ru:1');
        $input = ['base' => 'g0', 'theme' => 'agency', 'drafts' => [$id.':ru:1']];
        $tab = $this->token($this->post(self::PANEL, $input));
        $other = $this->token($this->post(self::PANEL, $input));
        $this->assertActiveGeneration(null);
        $this->post(self::PANEL, ['confirm' => substr($tab, 5)])->assertStatus(409);
        $this->confirm($other, 1);
        $history = $this->get(self::PANEL)->assertStatus(200)
            ->assertSee('g1 · agency')->assertSee('Автор '.self::PUBLISHER);
        self::assertMatchesRegularExpression('/g1 · agency.*\d{4}-\d{2}-\d{2}/s', $history->getContent());
        $this->post(self::PANEL, ['confirm' => $tab])->assertStatus(409)->assertSee('Пересчитать изменения');
        $input['base'] = 'g1';
        $this->confirm($this->token($this->post(self::PANEL, $input)->assertStatus(200)->assertSee('Основа g1')), 2);
        app(CandidateStore::class)->clearAll();
        $this->post(self::PANEL, ['confirm' => $other])->assertStatus(200)->assertSee('Повторное подтверждение');
        $this->assertActiveGeneration(2);
        $this->get('https://a.test/')->assertStatus(200)->assertSee('<title>Старт</title>', false);
        $this->confirm($this->token($this->post(self::PANEL, [
            'base' => 'g2', 'theme' => 'agency', 'withdraw' => [$this->withdrawal($id, 'ru')],
        ])), 3);
        $this->get('https://a.test/')->assertStatus(404);
        $this->confirm($this->token($this->post(self::PANEL, ['base' => 'g3', 'restore' => '2'])), 4);
        $this->get('https://a.test/')->assertStatus(200)->assertSee('<title>Старт</title>', false);
    }

    public function test_publish_and_withdraw_english_page_keeps_russian_revision_of_same_node(): void
    {
        $this->loginPublisher();
        $id = $this->withCredentials()->postJson('https://a.test/admin/content/pages', [
            'operationKey' => 'delivery-en', 'title' => 'Delivery', 'slug' => 'delivery', 'locale' => 'en',
        ])->assertStatus(201)->json('nodeId');
        $this->sealDocument($id, NodeKind::Page, new PageBody(null, 'delivery', ['title' => 'Доставка'], [
            'main' => new Slot('main', []),
        ]));
        $this->loginPublisher();
        $this->get(self::PANEL)->assertStatus(200)->assertSee('/en/delivery')
            ->assertSee('name="drafts[]" value="'.$id.':en:1"', false)
            ->assertSee('name="drafts[]" value="'.$id.':ru:1"', false)
            ->assertSee('/admin/content/editor/'.$id.'?locale=en', false);
        $input = ['base' => 'g0', 'theme' => 'agency'];
        $this->post(self::PANEL, $input + ['drafts' => [$id.':1']])->assertStatus(422);
        $this->post(self::PANEL, $input + ['drafts' => [$id.':en:2']])->assertStatus(409)->assertSee('stale_draft');
        $this->confirm($this->token($this->post(self::PANEL, $input + [
            'drafts' => [$id.':ru:1', $id.':en:1'],
        ])->assertStatus(200)->assertSee('/en/delivery')), 1);
        $this->get('https://a.test/en/delivery')->assertStatus(200)->assertSee('<html lang="en">', false)
            ->assertSee('<title>Delivery</title>', false)->assertSee('href="https://a.test/en/delivery"', false);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertSee('<title>Доставка</title>', false);
        $ru = $this->withdrawal($id, 'ru');
        $en = $this->withdrawal($id, 'en');
        $input['base'] = 'g1';
        $this->post(self::PANEL, $input + ['withdraw' => [$id.':en:99']])->assertStatus(409)->assertSee('stale_revision');
        $this->post(self::PANEL, $input + ['withdraw' => [$en], 'drafts' => [$id.':en:1']])->assertStatus(422);
        $this->assertActiveGeneration(1);
        $this->confirm($this->token($this->post(self::PANEL, $input + ['withdraw' => [$en]])), 2);
        $this->get('https://a.test/en/delivery')->assertStatus(404);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertSee('<title>Доставка</title>', false);
        self::assertSame($ru, $this->withdrawal($id, 'ru'));
    }

    public function test_own_https_menu_and_alias_block_withdrawal_until_menu_is_fixed(): void
    {
        foreach (['delivery', 'promo'] as $id) {
            $this->sealDocument($id, NodeKind::Page, new PageBody(null, $id, ['title' => $id], ['main' => new Slot('main', [])]));
        }
        $this->asPublisherA(function (): void {
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'),
                fn () => DB::table('sit_domains')->insert($this->siteA->key()->columns() + ['host' => 'www.a.test'])));
            app(CreateMenu::class)->handle($this->siteA, app(Viewer::class), 'ru');
            Livewire::test(EditPage::class, ['nodeId' => 'main-menu'])
                ->call('addMenuItem')->call('setMenuItem', 0, 'label', 'Акция')
                ->call('setMenuItem', 0, 'href', 'https://a.test/promo')
                ->call('addMenuItem')->call('setMenuItem', 1, 'label', 'Справка')
                ->call('setMenuItem', 1, 'href', 'https://docs.example.test/promo')
                ->call('save', 'menu-https')->assertStatus(200)->assertSet('status', 'accepted');
        });
        $this->loginPublisher();
        $this->confirm($this->token($this->post(self::PANEL, [
            'base' => 'g0', 'theme' => 'agency', 'drafts' => ['delivery:ru:1', 'promo:ru:1', 'main-menu:ru:2'],
        ])), 1);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertSee('href="https://a.test/promo"', false);
        $remove = ['base' => 'g1', 'theme' => 'agency', 'withdraw' => [$this->withdrawal('promo', 'ru')]];
        $this->post(self::PANEL, $remove)->assertStatus(422)->assertSee('dangling_menu_target');
        $this->assertActiveGeneration(1);
        $this->asPublisherA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'main-menu'])
            ->call('setMenuItem', 0, 'href', 'https://WWW.a.test/%70romo/?from=menu#offer')
            ->call('save', 'menu-alias')->assertStatus(200)->assertSet('status', 'accepted'));
        $this->loginPublisher();
        $alias = ['drafts' => ['main-menu:ru:3']];
        $this->token($this->post(self::PANEL, ['base' => 'g1', 'theme' => 'agency'] + $alias));
        $this->post(self::PANEL, $remove + $alias)->assertStatus(422)->assertSee('dangling_menu_target');
        $this->assertActiveGeneration(1);
        $this->get('https://a.test/promo')->assertStatus(200);
        $this->asPublisherA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'main-menu'])
            ->call('removeMenuItem', 0)->call('save', 'menu-fixed')->assertStatus(200)->assertSet('status', 'accepted'));
        $this->loginPublisher();
        $this->confirm($this->token($this->post(self::PANEL, $remove + ['drafts' => ['main-menu:ru:4']])), 2);
        $this->get('https://a.test/promo')->assertStatus(404);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertDontSee('href="https://a.test/promo"', false)
            ->assertDontSee('Акция')->assertSee('href="https://docs.example.test/promo"', false);
    }

    public function test_rollback_drops_unused_snapshot_but_still_checks_historical_consumer(): void
    {
        $this->seedPickupPointsAndPrepareSnapshot();
        $this->sealDocument('delivery', NodeKind::Page, new PageBody(null, 'delivery', ['title' => 'Доставка'], [
            'main' => new Slot('main', []),
        ]));
        $this->sealDocument('promo', NodeKind::Page, new PageBody(null, 'promo', ['title' => 'Пункты'], [
            'main' => new Slot('main', [new Placement('promo-2', 'studio.pickup-points', 1, 'default', null, ['collection' => 'city'])]),
        ]));
        $this->loginPublisher();
        $this->confirm($this->token($this->post(self::PANEL, [
            'base' => 'g0', 'theme' => 'agency', 'drafts' => ['delivery:ru:1'],
        ])), 1);
        $this->confirm($this->token($this->post(self::PANEL, [
            'base' => 'g1', 'theme' => 'agency', 'drafts' => ['promo:ru:1'],
        ])), 2);
        $this->get('https://a.test/promo')->assertStatus(200)->assertSee('Пункт на площади');
        $rows = app(GenerationRows::class);
        self::assertArrayHasKey('city', $rows->load($this->siteA, $rows->head($this->siteA))->snapshots);
        $this->asPublisherA(fn () => self::assertTrue(app(PointRows::class)->writeIfCurrent($this->siteA,
            new PointChange('info01', 'c1', 'Новый пункт', 'Тестовая площадь, 1', '10:00–20:00'), 1)));
        $this->loginPublisher();
        $this->get(self::PANEL)->assertStatus(200)->assertSee('Подготовить возврат к g1');
        $this->confirm($this->token($this->post(self::PANEL, ['base' => 'g2', 'restore' => '1'])), 3);
        self::assertSame([], $rows->load($this->siteA, $rows->head($this->siteA))->snapshots);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertSee('<title>Доставка</title>', false);
        $this->get('https://a.test/promo')->assertStatus(404);
        $this->post(self::PANEL, ['base' => 'g3', 'restore' => '2'])->assertStatus(409)->assertSee('source_changed');
        $this->assertActiveGeneration(3);
    }

    private function publicPages(int $generation, int $count, string $menu, string $target): void
    {
        foreach (['delivery' => 'Выдача', 'promo' => 'Где получить'] as $id => $title) {
            $this->get("https://a.test/$id")->assertStatus(200)->assertSee("<title>$title</title>", false)
                ->assertSee('href="/'.$target.'"', false)->assertSee($menu)->assertSee("Пункт выдачи #$count")
                ->assertDontSee('Пункт выдачи #'.($count + 1));
            $api = $this->get('https://a.test/api/v1/page?path=%2F'.$id, ['Accept' => 'application/json'])
                ->assertStatus(200)->assertJsonPath('generation', 'g'.$generation)
                ->assertJsonPath('pageId', $id)->assertJsonPath('canonical', "https://a.test/$id");
            $cards = (new NMinusOne)->read($api->json());
            self::assertCount($count, $cards);
            self::assertSame('Пункт на площади', $cards[0]['title']);
        }
    }

    public function test_shared_section_menu_withdrawal_and_restore_after_database_failure(): void
    {
        $this->seedPickupPointsAndPrepareSnapshot();
        $this->seedBaselineRevisions();
        $this->sealDocument('delivery', NodeKind::Page, new PageBody(null, 'delivery', ['title' => 'Выдача'], [
            'main' => new Slot('main', [new Placement('front-7', 'studio.pickup-points', 1, 'default', 'weekly', ['collection' => 'city'])]),
        ]), sharedSections: ['weekly' => ['limit' => 6]]);
        $this->loginPublisher();
        $this->get('https://a.test/admin/content/editor/delivery')->assertStatus(200)->assertSee('Выпуск и история');
        $this->confirm($this->token($this->post(self::PANEL, [
            'base' => 'g0', 'theme' => 'agency', 'drafts' => ['weekly:ru:1', 'delivery:ru:2', 'promo:ru:1', 'main-menu:ru:1'],
        ])), 1);
        $this->publicPages(1, 6, 'Выдача', 'delivery');

        $this->asPublisherA(function (): void {
            Livewire::test(EditPage::class, ['nodeId' => 'weekly'])->call('setSectionField', 'limit', '8')
                ->call('computeSectionImpact')->call('confirmScope')->call('save', 'weekly-eight')
                ->assertStatus(200)->assertSet('status', 'accepted');
            Livewire::test(EditPage::class, ['nodeId' => 'main-menu'])->call('setMenuItem', 0, 'label', 'Адреса')
                ->call('setMenuItem', 0, 'nodeId', 'promo')->call('save', 'menu-promo')
                ->assertStatus(200)->assertSet('status', 'accepted');
        });
        $this->loginPublisher();
        $this->post(self::PANEL, ['base' => 'g1', 'theme' => 'agency', 'drafts' => ['weekly:ru:1']])->assertStatus(409);
        $review = $this->post(self::PANEL, ['base' => 'g1', 'theme' => 'showcase', 'drafts' => ['weekly:ru:2', 'main-menu:ru:2']])
            ->assertStatus(200)->assertSee('изменится — 2')->assertSee('/delivery')->assertSee('Адреса → /promo');
        $this->assertActiveGeneration(1);
        $this->confirm($this->token($review), 2);
        $this->publicPages(2, 8, 'Адреса', 'promo');
        $remove = ['base' => 'g2', 'theme' => 'showcase', 'withdraw' => [$this->withdrawal('promo', 'ru')]];
        $this->post(self::PANEL, $remove)->assertStatus(422)->assertSee('dangling_menu_target');
        $this->assertActiveGeneration(2);
        $this->asPublisherA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'main-menu'])
            ->call('removeMenuItem', 0)->call('save', 'menu-empty')->assertStatus(200)->assertSet('status', 'accepted'));
        $this->loginPublisher();
        $this->confirm($this->token($this->post(self::PANEL, $remove + ['drafts' => ['main-menu:ru:3']])), 3);
        $this->get('https://a.test/promo')->assertStatus(404);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertDontSee('href="/promo"', false);
        $this->get('https://a.test/api/v1/page?path=%2Fpromo', ['Accept' => 'application/json'])->assertStatus(404);

        $restore = ['base' => 'g3', 'restore' => '2'];
        $failed = $this->token($this->post(self::PANEL, $restore));
        $armed = true;
        DB::listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_contains($event->sql, 'UPDATE pub_heads SET generation')) {
                $armed = false;
                throw new PublicationException('synthetic_after_cas', 503);
            }
        });
        $this->post(self::PANEL, ['confirm' => $failed])->assertStatus(503)->assertSee('synthetic_after_cas');
        self::assertFalse($armed);
        $this->assertActiveGeneration(3);
        self::assertSame(3, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
        $this->get(self::PANEL)->assertStatus(200)->assertSee('Подготовить возврат к g2')
            ->assertSee(self::PUBLISHER)->assertSee('main-menu')->assertSee('showcase');
        $this->confirm($this->token($this->post(self::PANEL, $restore)), 4);
        $this->publicPages(4, 8, 'Адреса', 'promo');
        $this->confirm($this->token($this->post(self::PANEL, ['base' => 'g4', 'restore' => '1'])), 5);
        $this->publicPages(5, 6, 'Выдача', 'delivery');
        $this->assertCleanScopeTickets();
    }

    public function test_revoked_image_blocks_confirmation_and_historical_return(): void
    {
        $this->sealDocument('delivery', NodeKind::Page, new PageBody(null, 'delivery', ['title' => 'Фото'], [
            'main' => new Slot('main', [new Placement('photo', 'core.image', 1, 'default')]),
        ]));
        $this->loginPublisher();
        $input = ['base' => 'g0', 'theme' => 'agency', 'drafts' => ['delivery:ru:1']];
        $this->confirm($this->token($this->post(self::PANEL, $input)), 1);
        $this->asPublisherA(function (): void {
            $panel = app(EditPage::class);
            $panel->mount('delivery');
            $panel->openImagePicker('photo', 'image');
            $panel->mediaFile = UploadedFile::fake()->createWithContent('photo.jpg', $this->generateRealJpeg());
            $panel->uploadImage();
            $panel->imageAlt = 'Фото пункта';
            $panel->chooseImage($panel->uploadedImage);
            $panel->save('t38-image');
            self::assertSame('accepted', $panel->status);
        });
        $this->loginPublisher();
        $this->confirm($this->token($this->post(self::PANEL, ['base' => 'g1', 'theme' => 'agency', 'drafts' => ['delivery:ru:2']])), 2);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertSee('Фото пункта');
        $rows = app(GenerationRows::class);
        $grant = $rows->load($this->siteA, $rows->head($this->siteA))->grants[0];
        $this->confirm($this->token($this->post(self::PANEL, ['base' => 'g2', 'restore' => '1'])), 3);
        $return = ['base' => 'g3', 'restore' => '2'];
        $pending = $this->token($this->post(self::PANEL, $return));
        $this->asPublisherA(fn () => app(RevokeGrant::class)->handle($this->siteA, app(Viewer::class),
            new GrantRef($grant['grantId'], $grant['version']), 't38-revoke', true));
        $this->post(self::PANEL, ['confirm' => $pending])->assertStatus(410);
        $this->post(self::PANEL, $return)->assertStatus(410);
        $this->get('https://a.test/delivery')->assertStatus(200)->assertDontSee('Фото пункта');
        $this->assertActiveGeneration(3);
    }
}
