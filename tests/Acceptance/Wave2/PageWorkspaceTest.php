<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Admin\RequireSite;
use App\Bridge\Boot\ProfileBootPlan;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\ContentServiceProvider;
use FlexCMS\Content\CreatePage;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\PageWorkspace;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\MediaPublication\MediaPublicationServiceProvider;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\PublicationServiceProvider;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Symfony\Component\Process\Process;
use Tests\Feature\Content\ContentTestCase;

require_once dirname(__DIR__, 2).'/Feature/Content/ContentTestCase.php';

final class PageWorkspaceTest extends ContentTestCase
{
    private const string PANEL = 'https://a.test/admin';

    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(self::class);
        // SchemaSets is resolved during schema setup: register the real providers before bootstrap.
        $app->booting(static function () use ($app): void {
            $app->register(MediaPublicationServiceProvider::class);
            $app->register(ContentServiceProvider::class);
            $app->register(PublicationServiceProvider::class);
        });
        $app->make(Kernel::class)->bootstrap();
        if (! is_string($app['config']->get('app.key')) || $app['config']->get('app.key') === '') {
            $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        }

        return $app;
    }

    private function input(string $key = 'create-one'): array
    {
        return ['operationKey' => $key, 'locale' => 'ru', 'title' => 'Новая страница',
            'slug' => 'new-page', 'description' => 'Синтетическое описание', 'index' => false];
    }

    private function login(): void
    {
        $this->post(self::PANEL.'/login', ['login_key' => 'editor', 'password' => 'cred-a'])
            ->assertStatus(302)->assertRedirect('/admin');
    }

    private function parseHtml(string $html): \DOMDocument
    {
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $dom;
    }

    private function link(string $html, string $text): string
    {
        $dom = $this->parseHtml($html);
        foreach ($dom->getElementsByTagName('a') as $anchor) {
            if ($anchor->textContent === $text) {
                return html_entity_decode($anchor->getAttribute('href'), ENT_QUOTES, 'UTF-8');
            }
        }
        self::fail('Panel did not provide an editor link for '.$text);
    }

    public function test_create_from_empty_panel_and_open_after_login(): void
    {
        $this->login();
        $panel = $this->get(self::PANEL)->assertStatus(200)->assertSee('Доступно страниц Content: 0')
            ->assertSee('Страниц пока нет')->assertSee('Создать страницу');
        $dom = $this->parseHtml($panel->getContent());
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@aria-label="Создать страницу"]')->item(0);
        self::assertNotNull($form);
        $key = $xpath->query('.//input[@name="operationKey"]', $form)->item(0)->getAttribute('value');
        $payload = $this->input($key);
        $payload['index'] = '0';
        $created = $this->post('https://a.test'.$form->getAttribute('action'), $payload)->assertStatus(303);
        $editorUrl = $created->headers->get('Location');
        self::assertStringContainsString('/admin/content/editor/', $editorUrl);
        $this->get($editorUrl)->assertStatus(200)->assertSee('Новая страница')->assertSee('Синтетическое описание')
            ->assertSee('new-page')->assertSee('setPageMetadata', false);

        $this->flushSession();
        $this->login();
        $panel = $this->get(self::PANEL.'?title='.rawurlencode('Новая').'&status=draft')
            ->assertStatus(200)->assertSee('Доступно страниц Content: 1')->assertSee('Черновик d1')->assertSee('/new-page');
        $link = $this->link($panel->getContent(), 'Новая страница');
        $this->get('https://a.test'.$link)->assertStatus(200)->assertSee('Синтетическое описание');
        $this->get(self::PANEL.'?title=missing&status=draft')->assertStatus(200)->assertSee('Доступно страниц Content: 0');
        $row = DB::table('cms_drafts')->sole();
        self::assertSame(1, DB::table('cms_nodes')->count());
        self::assertSame(0, DB::table('cms_revisions')->count(), 'Creation must not seal or publish');
        // T37-CONSUMER Option 1: one Sites policy consumer, with no copy of Content's body or SEO.
        self::assertSame(1, DB::table('sit_nodes')->count());
        $consumer = DB::table('sit_nodes')->sole();
        self::assertSame($row->node_id, $consumer->slug);
        self::assertSame('Content '.$row->node_id, $consumer->title);
        self::assertObjectNotHasProperty('document', $consumer);
        self::assertObjectNotHasProperty('seo', $consumer);
        self::assertNull($consumer->published_title, 'A policy consumer must not publish a Sites page');
        $this->asStaffA(fn () => self::assertSame($consumer->id,
            app(PageConsumers::class)->resolve($this->siteA, $row->node_id)?->id));
        $document = $this->readRowsInFreshConnection('cms_drafts', ['node_id' => $row->node_id]);
        $body = json_decode($document[0]['document'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['title' => 'Новая страница', 'description' => 'Синтетическое описание', 'index' => false],
            array_replace(['title' => '', 'description' => '', 'index' => true], $body['seo']));
        self::assertSame(['main' => []], $body['slots']);

        $this->flushSession();
        $before = $this->dbSnapshot();
        $this->get('https://a.test'.$link)->assertStatus(401);
        $this->postJson(self::PANEL.'/content/pages', ['slug' => []])->assertStatus(401);
        $this->get('https://a.test/pages/new-page')->assertStatus(404);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function test_content_comparison_title_does_not_enter_sites_title_validation(): void
    {
        $this->login();
        $payload = array_replace($this->input('comparison'), ['title' => '2 < 3 > 1', 'slug' => 'comparison']);
        $created = $this->postJson(self::PANEL.'/content/pages', $payload)->assertStatus(201);
        $this->postJson(self::PANEL.'/content/pages', $payload)->assertStatus(201)
            ->assertJsonPath('nodeId', $created->json('nodeId'));
        $body = json_decode(DB::table('cms_drafts')->sole()->document, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('2 < 3 > 1', $body['seo']['title']);
        self::assertSame(1, DB::table('sit_nodes')->count());
        self::assertSame('Content '.$created->json('nodeId'), DB::table('sit_nodes')->sole()->title);
        self::assertSame(0, DB::table('cms_revisions')->count());
    }

    public function test_technical_consumer_registration_requires_write_permission(): void
    {
        $this->login();
        $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $consumer = DB::table('sit_nodes')->sole();
        $this->asStaffA(fn () => app(RoleAdministration::class)
            ->setScope($this->editorRoleId, SitesModule::NODE, 'write', Scope::None));
        $before = $this->dbSnapshot();
        $sites = $this->readRowsInFreshConnection('sit_nodes', []);
        // Deny creation before even reading an invalid payload.
        $this->postJson(self::PANEL.'/content/pages', ['title' => []])->assertStatus(403);
        $this->asStaffA(function () use ($consumer): void {
            $authorization = app(Authorize::class);
            $viewer = app(Viewer::class);
            $authorization->handle($this->siteA, $viewer,
                new ActionRequest('panel', 'enter', []))->enforce();
            self::assertFalse($authorization->registerPageConsumer($this->siteA, $viewer, $consumer->id)->allowed);
            // Direct callers have the same denial, within a real admitted transaction.
            try {
                DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'),
                    fn () => app(PageConsumers::class)
                        ->register($this->siteA, $viewer, 'page-'.str_repeat('e', 64))));
                self::fail('Panel access alone cannot register a technical consumer');
            } catch (Denied $error) {
                self::assertSame(['forbidden', 403], [$error->getMessage(), $error->getCode()]);
            }
        });
        DB::purge('pgsql');
        self::assertSame($sites, $this->readRowsInFreshConnection('sit_nodes', []));
        self::assertSame($before, $this->dbSnapshot());
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
    }

    public function test_metadata_uses_draft_patch_and_discard_keeps_revision(): void
    {
        $this->login();
        $created = $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $nodeId = $created->json('nodeId');
        $this->get('https://a.test'.$created->json('editorUrl'))->assertStatus(200);
        app(RequireSite::class)->run($this->siteA, function () use ($nodeId): void {
            Livewire::test(EditPage::class, ['nodeId' => $nodeId, 'locale' => 'ru'])
                ->call('setPageMetadata', 'title', 'После редактирования')
                ->call('setPageMetadata', 'slug', 'edited-page')
                ->call('setPageMetadata', 'description', 'Новое описание')
                ->call('setPageMetadata', 'index', true)
                ->call('save', 'metadata-ui')->assertStatus(200)->assertSet('status', 'accepted');
            app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest($nodeId, 'ru', expectedDraftVersion: 2));
        });
        $revisions = $this->readRowsInFreshConnection('cms_revisions', ['node_id' => $nodeId]);
        self::assertStringNotContainsString('_creation', $revisions[0]['document']);
        $this->flushSession();
        $this->login();
        $panel = $this->get(self::PANEL)->assertStatus(200)->assertSee('После редактирования')->assertSee('/edited-page')->assertSee('Черновик d2');
        $this->get('https://a.test'.$this->link($panel->getContent(), 'После редактирования'))
            ->assertStatus(200)->assertSee('Новое описание')->assertSee('name="page-index" checked', false);
        $before = $this->dbSnapshot();
        $this->patchJson(self::PANEL.'/content/drafts/'.$nodeId, ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 2,
            'operationKey' => 'invalid-metadata', 'operations' => [['op' => 'set_page_metadata', 'slug' => 'bad/slug']]])->assertStatus(422);
        self::assertSame($before, $this->dbSnapshot());
        app(RequireSite::class)->run($this->siteA, function () use ($nodeId): void {
            Livewire::test(EditPage::class, ['nodeId' => $nodeId])->call('discardDraft')->assertStatus(200)->assertRedirect('/admin');
            self::assertNull(app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, $nodeId, 'ru')));
            $pages = app(PageWorkspace::class)->index($this->siteA, app(Viewer::class), published: [$nodeId => ['ru' => 1]]);
            self::assertSame([null, 1], [$pages[0]['draftVersion'], $pages[0]['activeRevision']]);
        });
        self::assertSame($revisions, $this->readRowsInFreshConnection('cms_revisions', ['node_id' => $nodeId]));
        $panel = $this->get(self::PANEL.'?status=revision')->assertStatus(200)->assertSee('Без черновика')->assertSee('После редактирования');
        // Creation is a permanent receipt, even after metadata edits and a discard tombstone.
        $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201)->assertJsonPath('nodeId', $nodeId);
        self::assertSame(1, DB::table('cms_nodes')->count());
        self::assertSame(1, DB::table('cms_drafts')->count());
        // Resuming a revision is an explicit panel command, never a fallback on editor GET.
        $this->get('https://a.test'.$created->json('editorUrl'))->assertStatus(404);
        $dom = $this->parseHtml($panel->getContent());
        $xpath = new \DOMXPath($dom);
        $resume = $xpath->query('//form[@aria-label="Продолжить от ревизии"]')->item(0);
        self::assertNotNull($resume);
        $repeat = $xpath->query('.//input[@name="operationKey"]', $resume)->item(0)->getAttribute('value');
        $revision = $xpath->query('.//input[@name="revision"]', $resume)->item(0)->getAttribute('value');
        $resumed = $this->post('https://a.test'.$resume->getAttribute('action'), ['operationKey' => $repeat, 'locale' => 'ru', 'revision' => $revision])->assertStatus(303);
        $this->get($resumed->headers->get('Location'))->assertStatus(200)->assertSee('Новое описание');
        self::assertSame(4, DB::table('cms_drafts')->value('version'));
        $this->post('https://a.test'.$resume->getAttribute('action'), ['operationKey' => $repeat, 'locale' => 'ru', 'revision' => $revision])->assertStatus(303);
        self::assertSame(4, DB::table('cms_drafts')->value('version'));
        app(RequireSite::class)->run($this->siteA, function () use ($nodeId): void {
            Livewire::test(EditPage::class, ['nodeId' => $nodeId])->call('setPageMetadata', 'slug', 'continued')
                ->call('save', 'resume-ui')->assertStatus(200)->assertSet('status', 'accepted');
        });
        self::assertSame(5, DB::table('cms_drafts')->value('version'));
        $this->postJson(self::PANEL.'/content/pages', array_replace($this->input(), ['title' => 'Другой ввод']))->assertStatus(409);
        $this->assertCleanScopeTickets();
    }

    public function test_invalid_input_and_auth_precede_payload_and_do_not_create_nodes(): void
    {
        $this->login();
        $before = $this->dbSnapshot();
        foreach (['', ' ', 'bad_slug', 'bad/slug', 'bad\\slug', 'a?b', '%2e%2e', '..'] as $slug) {
            $this->postJson(self::PANEL.'/content/pages', array_replace($this->input(), ['slug' => $slug]))->assertStatus(422);
        }
        foreach ([['title' => []], ['index' => 'false'], ['description' => []], ['nodeId' => 'foreign'], ['siteId' => self::SITE_B], ['operationKey' => '']] as $invalid) {
            $this->postJson(self::PANEL.'/content/pages', array_replace($this->input(), $invalid))->assertStatus(422);
        }
        $this->postJson('https://b.test/admin/content/pages', ['slug' => []])->assertStatus(401);
        $this->postJson('https://foreign.test/admin/content/pages', ['slug' => []])->assertStatus(404);
        $this->patchJson(self::PANEL.'/content/drafts/foreign', ['schemaRef' => 'b1', 'expectedVersion' => 0,
            'operationKey' => 'foreign', 'operations' => []])->assertStatus(404);
        self::assertSame($before, $this->dbSnapshot());
        $this->flushSession();
        $this->postJson(self::PANEL.'/content/pages', ['slug' => []])->assertStatus(401);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function test_invalid_changed_slug_leaves_database_unchanged(): void
    {
        $this->login();
        $nodeId = $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201)->json('nodeId');
        $before = $this->dbSnapshot();
        $this->patchJson(self::PANEL.'/content/drafts/'.$nodeId, ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 1,
            'operationKey' => 'bad-segment', 'operations' => [['op' => 'set_page_metadata', 'slug' => 'bad_slug']]])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_slug');
        $this->asStaffA(function (): void {
            try {
                app(CreatePage::class)->handle($this->siteA, app(Viewer::class),
                    fn () => array_replace($this->input('direct-invalid'), ['slug' => 'bad_slug']));
                self::fail('Direct creation must use the route owner validation too');
            } catch (ContentException $error) {
                self::assertSame(422, $error->httpStatus);
                self::assertSame('invalid_slug', $error->errorCode);
            }
        });
        self::assertSame($before, $this->dbSnapshot());
    }

    public function test_empty_title_still_provides_editor_link_after_new_login(): void
    {
        $this->login();
        $nodeId = $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201)->json('nodeId');
        foreach (['', '   '] as $offset => $title) {
            app(RequireSite::class)->run($this->siteA, function () use ($nodeId, $title, $offset): void {
                Livewire::test(EditPage::class, ['nodeId' => $nodeId])->call('setPageMetadata', 'title', $title)
                    ->call('save', 'empty-title-'.$offset)->assertStatus(200)->assertSet('status', 'accepted');
            });
            $this->flushSession();
            $this->login();
            $panel = $this->get(self::PANEL.'?title=new-page&status=draft')->assertStatus(200)
                ->assertSee('Доступно страниц Content: 1');
            $this->get('https://a.test'.$this->link($panel->getContent(), 'new-page'))->assertStatus(200);
        }
    }

    public function test_draft_addresses_use_home_parents_and_site_primary_locale(): void
    {
        $this->login();
        $home = $this->postJson(self::PANEL.'/content/pages', array_replace($this->input('home'),
            ['title' => 'Главная', 'slug' => 'home']))->assertStatus(201)->json('nodeId');
        $delivery = $this->postJson(self::PANEL.'/content/pages', array_replace($this->input('delivery-en'),
            ['title' => 'Delivery', 'slug' => 'delivery', 'locale' => 'en']))->assertStatus(201)->json('nodeId');
        $this->asStaffA(function () use ($home, $delivery): void {
            $normalized = app(CreatePage::class)->handle($this->siteA, app(Viewer::class),
                fn () => array_replace($this->input('direct-nfc'), ['slug' => "Cafe\u{0301}"]));
            self::assertSame('Café', app(DocumentRows::class)->readDraft($this->siteA,
                new DocumentKey($this->siteA, $normalized, 'ru'))->body->slug);
            // Existing W1 parent relationships are written only by Content's node/draft owners.
            $this->saveLegacyPage('child', 'child', 'Дочерняя', $home);
            $this->saveLegacyPage('grandchild', 'leaf', 'Лист', 'child');
            $paths = array_column(app(PageWorkspace::class)->index($this->siteA, app(Viewer::class)), 'path', 'nodeId');
            self::assertSame('/', $paths[$home]);
            self::assertSame('/child/leaf', $paths['grandchild']);
            $revisions = [];
            foreach ([$home => 'ru', $delivery => 'en', 'child' => 'ru', 'grandchild' => 'ru'] as $nodeId => $locale) {
                app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest($nodeId, $locale, expectedDraftVersion: 1));
                $key = new DocumentKey($this->siteA, $nodeId, $locale);
                $revisions[$nodeId][$locale] = app(DocumentRows::class)->read($this->siteA,
                    new RevisionKey($key, 1));
            }
            $routes = app(CompileRoutes::class)->handle($this->siteA, $revisions,
                new RouteContributions(1, 'a.test'));
            foreach ($routes->entries as $route) {
                if ($route->owner === 'cms.content' && $route->kind === 'canonical') {
                    self::assertSame($route->normalizedPath, $paths[$route->target]);
                }
            }
        });
        $panel = $this->get(self::PANEL)->assertStatus(200);
        $xpath = new \DOMXPath($this->parseHtml($panel->getContent()));
        self::assertStringContainsString('ru · /', $xpath->query('//article[@data-page="'.$home.'"]/p')->item(0)->textContent);
        self::assertSame('en · /en/delivery', trim($xpath->query('//article[@data-page="'.$delivery.'"]/p')->item(0)->textContent));
        self::assertSame('ru · /child/leaf', trim($xpath->query('//article[@data-page="grandchild"]/p')->item(0)->textContent));
    }

    private function saveLegacyPage(string $nodeId, string $slug, string $title, ?string $parentId = null): void
    {
        DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'),
            fn () => app(DocumentRows::class)->createNode($this->siteA, $nodeId, NodeKind::Page)));
        $initial = new DraftDocument(1, 1, NodeKind::Page,
            new DocumentKey($this->siteA, $nodeId, 'ru'), 0, null,
            new PageBody($parentId, $slug, ['title' => $title], ['main' => new Slot('main', [])]));
        app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
            new DraftPatch($nodeId, 'ru', 0, 'b1-studio-1', 'legacy-'.$nodeId, []), $initial);
    }

    public function test_w1_long_title_can_be_read_and_repaired_without_changing_revision(): void
    {
        $longTitle = str_repeat('Я', 256);
        $this->asStaffA(function () use ($longTitle): void {
            $this->saveLegacyPage('legacy', 'legacy', $longTitle);
            app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest('legacy', 'ru', expectedDraftVersion: 1));
        });
        $revision = $this->readRowsInFreshConnection('cms_revisions', ['node_id' => 'legacy']);
        $this->login();
        $created = $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $panel = $this->get(self::PANEL)->assertStatus(200)->assertSee('Доступно страниц Content: 2')->assertSee($longTitle);
        $this->get('https://a.test'.$this->link($panel->getContent(), $longTitle))->assertStatus(200);
        $this->get('https://a.test'.$created->json('editorUrl'))->assertStatus(200);
        // Only supplied metadata is validated: another field may be fixed before the old title.
        $this->patchJson(self::PANEL.'/content/drafts/legacy', ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 1,
            'operationKey' => 'legacy-description', 'operations' => [['op' => 'set_page_metadata', 'seo' => ['description' => 'Исправление']]]])->assertStatus(200);
        $before = $this->dbSnapshot();
        $this->patchJson(self::PANEL.'/content/drafts/legacy', ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 2,
            'operationKey' => 'new-long-title', 'operations' => [['op' => 'set_page_metadata', 'seo' => ['title' => $longTitle]]]])->assertStatus(422);
        self::assertSame($before, $this->dbSnapshot());
        $this->patchJson(self::PANEL.'/content/drafts/legacy', ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 2,
            'operationKey' => 'legacy-repair', 'operations' => [['op' => 'set_page_metadata', 'seo' => ['title' => 'Исправлено']]]])->assertStatus(200);
        $this->asStaffA(function () use ($longTitle): void {
            $rows = app(DocumentRows::class);
            $key = new DocumentKey($this->siteA, 'legacy', 'ru');
            self::assertSame('Исправлено', $rows->readDraft($this->siteA, $key)->body->seo['title']);
            self::assertSame($longTitle, $rows->read($this->siteA, new RevisionKey($key, 1))->body->seo['title']);
        });
        self::assertSame($revision, $this->readRowsInFreshConnection('cms_revisions', ['node_id' => 'legacy']));
        $this->flushSession();
        $this->login();
        $panel = $this->get(self::PANEL)->assertStatus(200);
        $this->get('https://a.test'.$this->link($panel->getContent(), 'Исправлено'))->assertStatus(200)->assertSee('Исправление');
    }

    public function test_published_address_comes_from_canonical_of_active_generation(): void
    {
        $applied = app(SchemaMigrator::class)->migrateSets(
            ['flexcms/media-publication:tenant', 'flexcms/publication:tenant'], 'pgsql');
        self::assertContains('2026_12_16_000300_create_pub_tables', $applied);
        $plan = app(ProfileBootPlan::class);
        app()->instance(ProfileBootPlan::class, new ProfileBootPlan(
            $plan->profile, $plan->providers, $plan->modules, $plan->permissions, $plan->writers, $plan->lock,
            $plan->schemaMap, $plan->schemaModules + ['flexcms/publication' => 1]));
        $this->asStaffA(function (): void {
            $this->saveLegacyPage('published', 'home', 'Опубликована');
            app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest('published', 'ru', expectedDraftVersion: 1));
            // Seed Publication through its owner, retaining an old generation and redirects.
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function (): void {
                $owner = app(GenerationRows::class);
                $owner->ensureHead($this->siteA);
                foreach ([1 => '/stale', 2 => '/'] as $generation => $path) {
                    $routes = [new RouteEntry(self::SITE_A, 'ru', $generation, $path, 'cms.content', 'published', 'canonical', true),
                        new RouteEntry(self::SITE_A, 'ru', $generation, '/redirect-'.$generation, 'cms.content', 'published', 'redirect', false),
                        new RouteEntry(self::SITE_A, 'en', $generation, '/en/different', 'cms.content', 'published', 'canonical', true),
                        new RouteEntry(self::SITE_A, 'ru', $generation, '/catalog-other', 'store.catalog', 'published', 'canonical', true)];
                    $manifest = Manifest::create(self::INSTALL, self::SITE_A, 'ru', $generation,
                        $generation === 1 ? null : 1, 'b1-studio-1', 'agency', ['published' => ['ru' => 1]], $routes);
                    $owner->insertGeneration($this->siteA, $manifest, 'workspace-pub-'.$generation,
                        hash('sha256', 'input-'.$generation), self::EDITOR, hash('sha256', 'impact'),
                        (string) Str::uuid(), new \DateTimeImmutable);
                    $owner->insertRoutes($this->siteA, $generation, new RouteMap(
                        $routes, [], 'a.test', [], [], [], hash('sha256', 'routes-'.$generation)));
                    self::assertTrue($owner->advance($this->siteA, new ExpectedHead($generation === 1 ? null : 1), $manifest));
                }
            }));
        });
        $this->login();
        $this->patchJson(self::PANEL.'/content/drafts/published', ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 1,
            'operationKey' => 'unpublished-address', 'operations' => [['op' => 'set_page_metadata', 'slug' => 'future']]])->assertStatus(200);
        $panel = $this->get(self::PANEL)->assertStatus(200)->assertSee('Действующая ревизия: r1');
        $xpath = new \DOMXPath($this->parseHtml($panel->getContent()));
        self::assertSame('ru · /future', trim($xpath->query('//article[@data-page="published"]/p')->item(0)->textContent));
        self::assertSame('Опубликованный адрес: /', trim($xpath->query('//article[@data-page="published"]/*[@data-active-path]')->item(0)->textContent));
        $this->asStaffA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'published'])->call('discardDraft')->assertStatus(200));
        $panel = $this->get(self::PANEL)->assertStatus(200)->assertDontSee('/stale')->assertDontSee('/redirect-2')->assertDontSee('/catalog-other');
        $xpath = new \DOMXPath($this->parseHtml($panel->getContent()));
        self::assertSame('ru · /', trim($xpath->query('//article[@data-page="published"]/p')->item(0)->textContent));
    }

    public function test_verified_composition_registers_workspace_without_test_provider_override(): void
    {
        $root = getcwd();
        $planPath = $root.'/bootstrap/plan.json';
        $original = file_get_contents($planPath);
        $plan = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $plan['schemaModules']);
        self::assertFalse(file_exists($root.'/packages/content'));
        // Supply the module package in the disposable host, retaining the RO vendor and real boot.
        symlink($this->repoRoot.'/packages/content', $root.'/packages/content');
        try {
            $plan['schemaModules'] = ['flexcms/content' => 1];
            file_put_contents($planPath, json_encode($plan, JSON_THROW_ON_ERROR));
            $env = ['PROFILE_PLAN_SHA256' => hash_file('sha256', $planPath)];
            $probe = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', '-r', <<<'PHP'
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->getProvider(\FlexCMS\Content\ContentServiceProvider::class) || !view()->exists('content::workspace')) {
    throw new \RuntimeException('Content workspace is not wired by SitePanel');
}
$found = false;
foreach (app('router')->getRoutes() as $route) {
    if ($route->uri() === 'admin/content/pages' && in_array('POST', $route->methods(), true)) { $found = true; }
}
if (!$found) { throw new \RuntimeException('Creation endpoint is not registered'); }
echo 'verified-content-workspace';
PHP], $root, $env);
            $probe->mustRun();
            self::assertSame('verified-content-workspace', $probe->getOutput());
        } finally {
            file_put_contents($planPath, $original);
            unlink($root.'/packages/content');
        }
    }

    public function test_invisible_pages_are_excluded_from_results_and_count(): void
    {
        $this->login();
        $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $this->asStaffA(fn () => app(RoleAdministration::class)->assign($this->editorRoleId, $this->editorB));
        $foreign = $this->asStaffB(fn () => app(CreatePage::class)->handle($this->siteB, app(Viewer::class),
            fn () => array_replace($this->input('foreign'), ['title' => 'Чужая страница', 'slug' => 'foreign-page', 'locale' => 'en'])));
        $this->login();
        $this->get(self::PANEL)->assertStatus(200)->assertSee('Доступно страниц Content: 1')
            ->assertDontSee($foreign)->assertDontSee('Чужая страница')->assertDontSee('foreign-page');
        $before = $this->dbSnapshot();
        $this->patchJson(self::PANEL.'/content/drafts/'.$foreign, ['schemaRef' => 'b1', 'expectedVersion' => 1,
            'operationKey' => 'foreign', 'operations' => []])->assertStatus(404);
        $this->get(self::PANEL.'/content/editor/'.$foreign.'?locale=en')->assertStatus(404);
        self::assertSame($before, $this->dbSnapshot());
        $this->asStaffA(fn () => app(RoleAdministration::class)->setScope($this->editorRoleId, SitesModule::NODE, 'preview', Scope::None));
        $before = $this->dbSnapshot();
        $this->get(self::PANEL)->assertStatus(200)->assertSee('Доступно страниц Content: 0')
            ->assertDontSee('Новая страница')->assertDontSee('new-page')->assertDontSee($foreign);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function test_failure_between_node_and_draft_rolls_back_and_retry_is_clean(): void
    {
        $failure = new \RuntimeException('interrupt first draft');
        $armed = true;
        DB::listen(static function (QueryExecuted $event) use ($failure, &$armed): void {
            if ($armed && str_contains($event->sql, 'insert into "cms_nodes"')) {
                $armed = false;
                self::assertTrue($event->connection->getPdo()->inTransaction());
                self::assertSame(1, $event->connection->table('cms_nodes')->count());
                self::assertSame(0, $event->connection->table('cms_drafts')->count());
                throw $failure;
            }
        });
        try {
            $this->asStaffA(fn () => app(CreatePage::class)->handle($this->siteA, app(Viewer::class), fn () => $this->input()));
            self::fail('Expected interruption');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        DB::purge('pgsql');
        self::assertSame([], $this->readRowsInFreshConnection('cms_nodes', []));
        self::assertSame([], $this->readRowsInFreshConnection('cms_drafts', []));
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
        $this->login();
        $created = $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201)->assertJsonPath('nodeId', $created->json('nodeId'));
        self::assertSame(1, DB::table('cms_nodes')->count());
        self::assertSame([1], DB::table('cms_drafts')->pluck('version')->all());
        $this->assertCleanScopeTickets();
    }

    public function test_concurrent_creation_uses_one_identity_and_permanent_receipt(): void
    {
        $registry = $this->workDir.'/registry.ser';
        $config = $this->workDir.'/contender.json';
        $ready = $this->workDir.'/contender.ready';
        $worker = $this->workDir.'/contender.php';
        file_put_contents($registry, serialize($this->registry));
        file_put_contents($config, json_encode(['repo' => $this->repoRoot, 'registry' => $registry,
            'ready' => $ready, 'authId' => $this->editorA->getAuthIdentifier(), 'payload' => $this->input('concurrent')], JSON_THROW_ON_ERROR));
        file_put_contents($worker, <<<'PHP'
<?php
declare(strict_types=1);
require getcwd().'/vendor/autoload.php';
$cfg = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
require $cfg['repo'].'/tests/Feature/Content/ContentTestCase.php';
$app = require getcwd().'/bootstrap/app.php';
$app->booting(fn () => $app->register(\FlexCMS\Content\ContentServiceProvider::class));
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->instance(\FlexCMS\Render\Data\BlockRegistry::class, unserialize(file_get_contents($cfg['registry']), ['allowed_classes' => true]));
$request = \Illuminate\Http\Request::create('https://a.test/');
$app->instance('request', $request);
$scope = app(\FlexCMS\Sites\ResolveSite::class)->handle(\FlexCMS\Sites\SiteInput::http($request));
$user = app(\FlexCMS\Sites\Auth\SiteUserProvider::class)->retrieveById($cfg['authId']);
if (!$user instanceof \FlexCMS\Sites\Auth\SiteUser) { throw new \RuntimeException('Contender authentication failed'); }
auth()->guard()->setUser($user);
$pid = (int) \Illuminate\Support\Facades\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
file_put_contents($cfg['ready'], (string) $pid);
$nodeId = app(\FlexCMS\Sites\Context\SiteExecution::class)->run($scope, \FlexCMS\Sites\Viewer::authenticated($scope),
    fn () => app(\FlexCMS\Content\CreatePage::class)->handle($scope, app(\FlexCMS\Sites\Viewer::class), fn () => $cfg['payload']));
echo json_encode(['nodeId' => $nodeId, 'pid' => $pid], JSON_THROW_ON_ERROR), "\n";
PHP);
        // Symfony filters putenv-only values against $_SERVER; topology is created in setUp().
        $env = ['SITES_TOPOLOGY' => $this->topology,
            'SITES_DEPLOYMENT' => getenv('SITES_DEPLOYMENT'),
            'T09_APP_CLUSTER' => getenv('T09_APP_CLUSTER'),
            'T09_CONTROL_CLUSTER' => getenv('T09_CONTROL_CLUSTER')];
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', $worker, $config], getcwd(), $env);
        $process->setTimeout(40);
        $observed = false;
        $started = false;
        config(['database.connections.t32_observer' => config('database.connections.pgsql')]);
        DB::listen(function (QueryExecuted $event) use ($process, $ready, &$observed, &$started): void {
            if ($started || ! str_contains($event->sql, 'insert into "cms_nodes"')) {
                return;
            }
            $started = true;
            $parent = (int) $event->connection->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            $process->start();
            $observer = DB::connection('t32_observer');
            self::assertNotSame($parent, (int) $observer->selectOne('SELECT pg_backend_pid() AS pid')->pid);
            $deadline = microtime(true) + 20;
            do {
                if (is_file($ready)) {
                    $child = (int) file_get_contents($ready);
                    self::assertNotSame($parent, $child);
                    $wait = $observer->selectOne('SELECT wait_event, ? = ANY(pg_blocking_pids(pid)) AS blocked FROM pg_stat_activity WHERE pid = ?', [$parent, $child]);
                    if ($wait !== null && $wait->blocked && $wait->wait_event === 'advisory') {
                        $observed = true;
                        break;
                    }
                }
                if (! $process->isRunning()) {
                    self::fail('Contender exited before contention: '.$process->getErrorOutput().$process->getOutput());
                }
                usleep(25000);
            } while (microtime(true) < $deadline);
            self::assertTrue($observed, 'Independent PostgreSQL contender must wait on the creation key');
        });
        try {
            $nodeId = $this->asStaffA(fn () => app(CreatePage::class)->handle($this->siteA, app(Viewer::class), fn () => $this->input('concurrent')));
            self::assertTrue($observed);
            self::assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
            $result = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($nodeId, $result['nodeId']);
            self::assertSame(1, count($this->readRowsInFreshConnection('cms_nodes', [])));
            $drafts = $this->readRowsInFreshConnection('cms_drafts', []);
            self::assertCount(1, $drafts);
            self::assertSame(1, $drafts[0]['version']);
            $this->login();
            $before = $this->dbSnapshot();
            foreach ([['title' => 'Changed'], ['locale' => 'en'], ['slug' => 'other']] as $change) {
                $this->postJson(self::PANEL.'/content/pages', array_replace($this->input('concurrent'), $change))->assertStatus(409);
            }
            self::assertSame($before, $this->dbSnapshot());
            $this->assertCleanScopeTickets();
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
            DB::purge('t32_observer');
        }
    }
}
