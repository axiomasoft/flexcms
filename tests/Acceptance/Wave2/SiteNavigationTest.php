<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Content\CreateMenu;
use FlexCMS\Content\CreatePage;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class SiteNavigationTest extends PublicationTestCase
{
    private function createPage(string $key, string $slug): string
    {
        return $this->asPublisherA(fn () => app(CreatePage::class)->handle($this->siteA, app(Viewer::class),
            fn () => ['operationKey' => $key, 'title' => $key, 'slug' => $slug, 'index' => true]));
    }

    private function seal(string $id): int
    {
        return $this->asPublisherA(function () use ($id): int {
            $draft = app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, $id, 'ru'));

            return app(SealRevision::class)->handle($this->siteA, app(Viewer::class),
                new SealRequest($id, 'ru', $draft->version))->revision;
        });
    }

    private function prepare(array $revisions, ?int $base = null, string $purpose = 'publish'): PublicationCandidate
    {
        return $this->asPublisherA(fn () => app(PreparePublication::class)->handle($this->siteA, app(Viewer::class),
            new ChangeSet($base, $revisions, purpose: $purpose, reservedSubtrees: ['/shop']), 't36-session'));
    }

    private function publish(PublicationCandidate $candidate): int
    {
        return $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, app(Viewer::class),
            PublishInput::fromCandidate($candidate, 't36-g'.$candidate->nextGeneration)))->generation;
    }

    private function edit(string $id, callable $work): void
    {
        $this->asPublisherA(fn () => $work(Livewire::test(EditPage::class, ['nodeId' => $id])));
    }

    public function test_parent_choice_survives_form_round_trip_and_direct_patch(): void
    {
        $parent = $this->createPage('Parent', 'parent');
        $child = $this->createPage('Child', 'child');
        $this->edit($child, fn ($ui) => $ui->call('setPageMetadata', 'parentId', $parent)
            ->call('save', 'parent-ui')->assertStatus(200)->assertSet('status', 'accepted'));
        $this->asPublisherA(function () use ($parent, $child): void {
            $rows = app(DocumentRows::class);
            self::assertSame($parent, $rows->readDraft($this->siteA, new DocumentKey($this->siteA, $child, 'ru'))->body->parentId);
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                new DraftPatch($child, 'ru', 2, $this->registry->releaseId, 'direct-parent', [['op' => 'set_page_metadata', 'parentId' => null]]));
            self::assertNull($rows->readDraft($this->siteA, new DocumentKey($this->siteA, $child, 'ru'))->body->parentId);
        });
        $this->assertCleanScopeTickets();
    }

    public function test_home_nested_menu_rename_single_hop_and_rollback_generation(): void
    {
        $home = $this->createPage('Home', 'landing');
        $parent = $this->createPage('Company', 'company');
        $child = $this->createPage('Contact', 'contact');
        $this->edit($home, fn ($ui) => $ui->call('chooseHome')->call('save', 'home-ui')->assertStatus(200));
        $this->edit($parent, fn ($ui) => $ui->call('setPageMetadata', 'parentId', $home)->call('save', 'parent-home')->assertStatus(200));
        $this->edit($child, fn ($ui) => $ui->call('setPageMetadata', 'parentId', $parent)->call('setPageMetadata', 'index', false)
            ->call('save', 'child-parent')->assertStatus(200));
        $this->edit($home, fn ($ui) => $ui->call('openMenu')->assertStatus(200)->assertRedirect('/admin/content/editor/main-menu?locale=ru'));
        $this->asPublisherA(fn () => self::assertSame('main-menu', app(CreateMenu::class)->handle($this->siteA, app(Viewer::class), 'ru')));
        $this->edit('main-menu', fn ($ui) => $ui->assertSee('Меню сайта')->call('addMenuItem')
            ->call('setMenuItem', 0, 'label', 'Главная')->call('setMenuItem', 0, 'nodeId', $home)
            ->call('addMenuItem')->call('setMenuItem', 1, 'label', 'Контакты')->call('setMenuItem', 1, 'nodeId', $child)
            ->call('moveMenuItem', 1, -1)->call('addMenuItem')->call('setMenuItem', 2, 'label', 'Справка')
            ->call('setMenuItem', 2, 'href', 'https://docs.example.test/help')->call('save', 'menu-ui')->assertStatus(200)->assertSet('status', 'accepted'));
        $revs = [];
        foreach ([$home, $parent, $child, 'main-menu'] as $id) {
            $revs[$id]['ru'] = $this->seal($id);
        }
        $g1 = $this->prepare($revs);
        self::assertNotContains('/company/contact', array_column($g1->routeMap->sitemap, 'path'));
        self::assertContains('/', array_column($g1->routeMap->sitemap, 'path'));
        self::assertSame(1, $this->publish($g1));
        $this->flushSession();
        $root = $this->get('https://a.test/')->assertStatus(200)->assertSee('href="/company/contact"', false)
            ->assertSee('href="https://docs.example.test/help"', false);
        self::assertLessThan(strpos($root->getContent(), '>Главная</a>'), strpos($root->getContent(), '>Контакты</a>'));
        $this->get('https://a.test/company/contact')->assertStatus(200)->assertSee('href="https://a.test/company/contact"', false);

        $this->edit($child, fn ($ui) => $ui->call('setPageMetadata', 'slug', 'reach')->call('save', 'rename-one')->assertStatus(200));
        $g2 = $this->prepare([$child => ['ru' => $this->seal($child)]], 1);
        self::assertSame(2, $this->publish($g2));
        $this->edit($child, fn ($ui) => $ui->call('setPageMetadata', 'slug', 'visit')->call('save', 'rename-two')->assertStatus(200));
        $g3 = $this->prepare([$child => ['ru' => $this->seal($child)]], 2);
        self::assertSame(3, $this->publish($g3));
        foreach (['/company/contact', '/company/reach'] as $old) {
            $this->get('https://a.test'.$old)->assertStatus(301)->assertRedirect('https://a.test/company/visit');
        }
        $this->get('https://a.test/company/visit')->assertStatus(200)->assertSee('href="https://a.test/company/visit"', false);
        $this->get('https://a.test/')->assertStatus(200)->assertSee('href="/company/visit"', false)->assertDontSee('href="/company/contact"', false);
        $this->getJson('https://a.test/api/v1/page?path=%2Fcompany%2Fvisit')->assertStatus(422);
        $this->get('https://a.test/api/v1/page?path=%2Fcompany%2Fvisit', ['Accept' => 'application/json'])->assertStatus(200)->assertJsonPath('pageId', $child)
            ->assertJsonPath('canonical', 'https://a.test/company/visit');
        self::assertNotContains('/company/visit', array_column($g3->routeMap->sitemap, 'path'));

        // Change home and menu in the same generation; restore the prior sealed set as a new generation.
        $this->edit($home, fn ($ui) => $ui->call('setPageMetadata', 'slug', 'welcome')->call('save', 'retire-home')->assertStatus(200));
        $this->edit($parent, fn ($ui) => $ui->call('chooseHome')->call('save', 'new-home')->assertStatus(200));
        $this->edit('main-menu', fn ($ui) => $ui->call('moveMenuItem', 0, 1)->call('save', 'menu-reorder')->assertStatus(200));
        $replacement = [$home => ['ru' => $this->seal($home)], $parent => ['ru' => $this->seal($parent)],
            'main-menu' => ['ru' => $this->seal('main-menu')]];
        // Exercise the public compiler directly for both default and prefixed home paths.
        $this->asPublisherA(function () use ($g3, $replacement, $parent): void {
            $rows = app(DocumentRows::class);
            foreach (['ru' => '/', 'en' => '/en'] as $locale => $root) {
                $nodes = [];
                foreach (array_replace($g3->manifest->nodes, $replacement) as $id => $revisions) {
                    $nodes[$id][$locale] = $rows->read($this->siteA,
                        new RevisionKey(new DocumentKey($this->siteA, $id, 'ru'), $revisions['ru']));
                }
                $previous = array_map(fn (RouteEntry $entry) => new RouteEntry(
                    siteId: $entry->siteId, locale: $locale, generation: $entry->generation,
                    normalizedPath: $locale === 'ru' ? $entry->normalizedPath
                        : '/en'.($entry->normalizedPath === '/' ? '' : $entry->normalizedPath),
                    owner: $entry->owner, target: $entry->target, kind: $entry->kind, indexable: $entry->indexable,
                ), $g3->routeMap->entries);
                $map = app(CompileRoutes::class)->handle($this->siteA, $nodes,
                    new RouteContributions(4, 'a.test', previousRoutes: $previous));
                $homes = array_values(array_filter($map->entries, fn (RouteEntry $entry) => $entry->normalizedPath === $root));
                self::assertCount(1, $homes);
                self::assertSame('canonical', $homes[0]->kind);
                self::assertSame($parent, $homes[0]->target);
                foreach (['gone', 'redirect'] as $kind) {
                    $protected = array_map(fn (RouteEntry $entry) => $entry->normalizedPath !== $root ? $entry : new RouteEntry(
                        siteId: $entry->siteId, locale: $entry->locale, generation: $entry->generation,
                        normalizedPath: $root, owner: $entry->owner, target: $entry->target, kind: $kind, indexable: false,
                    ), $previous);
                    try {
                        app(CompileRoutes::class)->handle($this->siteA, $nodes,
                            new RouteContributions(4, 'a.test', previousRoutes: $protected));
                        self::fail('Home transfer must not reclaim a historical '.$kind.' route');
                    } catch (PublicationException $e) {
                        self::assertSame('previous_route_conflict', $e->errorCode);
                        self::assertSame(409, $e->httpStatus);
                    }
                }
            }
        });
        $g4 = $this->prepare($replacement, 3);
        self::assertSame(4, $this->publish($g4));
        $this->get('https://a.test/')->assertStatus(200)->assertSee('<title>Company</title>', false);
        $rollback = $this->prepare($g1->manifest->nodes, 4, 'rollback');
        self::assertSame(5, $this->publish($rollback));
        $this->get('https://a.test/')->assertStatus(200)->assertSee('<title>Home</title>', false)->assertSee('href="/company/contact"', false);
        $this->get('https://a.test/company/contact')->assertStatus(200);
        $this->get('https://a.test/company/visit')->assertStatus(301)->assertRedirect('https://a.test/company/contact');
        self::assertSame($g1->manifest->nodes, $rollback->manifest->nodes);
        $this->assertCleanScopeTickets();
    }

    public function test_first_menu_discard_before_seal_can_reopen_and_save(): void
    {
        $home = $this->createPage('Home', 'home');
        $this->edit($home, fn ($ui) => $ui->call('openMenu')->assertStatus(200)
            ->assertRedirect('/admin/content/editor/main-menu?locale=ru'));
        $this->edit('main-menu', fn ($ui) => $ui->assertSet('form.expectedVersion', 1)
            ->call('discardDraft')->assertStatus(200));
        $this->asPublisherA(function (): void {
            $rows = app(DocumentRows::class);
            $key = new DocumentKey($this->siteA, 'main-menu', 'ru');
            self::assertSame(NodeKind::Menu, $rows->findNode($this->siteA, 'main-menu')['kind']);
            self::assertNull($rows->readDraft($this->siteA, $key));
            self::assertSame(0, $rows->latestRevisionNumber($this->siteA, $key));
        });
        $this->edit($home, fn ($ui) => $ui->call('openMenu')->assertStatus(200)
            ->assertRedirect('/admin/content/editor/main-menu?locale=ru'));
        $this->edit('main-menu', fn ($ui) => $ui->assertStatus(200)->assertSet('form.expectedVersion', 3)
            ->assertSee('Меню сайта')->assertSet('form.menuItems', [])
            ->call('addMenuItem')->call('setMenuItem', 0, 'label', 'Home')
            ->call('setMenuItem', 0, 'nodeId', $home)->call('save', 'first-discard-reopened')
            ->assertStatus(200)->assertSet('status', 'accepted'));
        $this->asPublisherA(function () use ($home): void {
            $rows = app(DocumentRows::class);
            $key = new DocumentKey($this->siteA, 'main-menu', 'ru');
            $draft = $rows->readDraft($this->siteA, $key);
            self::assertSame(4, $draft->version);
            self::assertCount(1, $draft->body->items);
            self::assertSame('Home', $draft->body->items[0]->label);
            self::assertSame($home, $draft->body->items[0]->targetNodeId);
            self::assertSame(0, $rows->latestRevisionNumber($this->siteA, $key));
            // Direct entry uses the same owner and leaves an active draft unchanged.
            self::assertSame('main-menu', app(CreateMenu::class)->handle($this->siteA, app(Viewer::class), 'ru'));
            $unchanged = $rows->readDraft($this->siteA, $key);
            self::assertSame($draft->version, $unchanged->version);
            self::assertSame($draft->toEnvelopeArray(), $unchanged->toEnvelopeArray());
        });
        $this->assertCleanScopeTickets();
    }

    public function test_menu_resume_after_discard_preserves_and_reorders_selected_revision(): void
    {
        $home = $this->createPage('Home', 'home');
        $child = $this->createPage('Child', 'child');
        $this->edit($home, fn ($ui) => $ui->call('openMenu')->assertStatus(200));
        $this->edit('main-menu', fn ($ui) => $ui->call('addMenuItem')
            ->call('setMenuItem', 0, 'label', 'Home')->call('setMenuItem', 0, 'nodeId', $home)
            ->call('addMenuItem')->call('setMenuItem', 1, 'label', 'Child')->call('setMenuItem', 1, 'nodeId', $child)
            ->call('save', 'resume-seed')->assertSet('status', 'accepted'));
        $revision = $this->seal('main-menu');
        $this->edit('main-menu', fn ($ui) => $ui->call('discardDraft')->assertStatus(200));
        $this->edit($home, fn ($ui) => $ui->call('openMenu')->assertRedirect('/admin/content/editor/main-menu?locale=ru'));
        $this->edit('main-menu', fn ($ui) => $ui->assertSee('Сохранённая ревизия меню')
            ->call('selectMenuRevision', $revision)->assertSet('form.expectedVersion', 0)
            ->assertSet('form.menuItems.0.nodeId', $home)->assertSet('form.menuItems.1.nodeId', $child)
            ->call('moveMenuItem', 1, -1)->call('save', 'menu-resume-reorder')->assertStatus(200)->assertSet('status', 'accepted'));
        $this->asPublisherA(function () use ($home, $child, $revision): void {
            $rows = app(DocumentRows::class);
            $key = new DocumentKey($this->siteA, 'main-menu', 'ru');
            self::assertSame([$child, $home], array_map(fn ($item) => $item->targetNodeId, $rows->readDraft($this->siteA, $key)->body->items));
            self::assertSame([$home, $child], array_map(fn ($item) => $item->targetNodeId,
                $rows->read($this->siteA, new RevisionKey($key, $revision))->body->items));
        });
        $this->seal('main-menu');
        $this->flushSession();
        $this->post('https://a.test/admin/login', ['login_key' => 'publisher', 'password' => 'cred-p'])->assertStatus(302);
        $before = $this->dbSnapshot();
        $this->postJson('https://a.test/admin/content/pages/main-menu/resume', ['locale' => 'ru', 'revision' => $revision,
            'operationKey' => 'resume-active'])->assertStatus(409);
        self::assertSame($before, $this->dbSnapshot());
        $this->edit('main-menu', fn ($ui) => $ui->call('discardDraft')->assertStatus(200));
        $this->postJson('https://a.test/admin/content/pages/main-menu/resume', ['locale' => 'ru', 'revision' => $revision,
            'operationKey' => 'resume-http'])->assertStatus(200);
        $this->assertCleanScopeTickets();
    }

    public function test_legacy_menu_can_be_read_repaired_and_published_without_unsafe_href(): void
    {
        $home = $this->createPage('Home', 'home');
        $homeRevision = $this->seal($home);
        // Synthetic pre-policy storage, using the unchanged BASE serialization and owners.
        // No historical snapshot files are edited and all reads retain normal site authorization.
        $legacyKey = $this->asPublisherA(function () {
            $rows = app(DocumentRows::class);
            $rows->createNode($this->siteA, 'main-menu', NodeKind::Menu);
            $key = new DocumentKey($this->siteA, 'main-menu', 'ru');
            $revisionKey = new RevisionKey($key, 1);
            $body = new MenuBody([new InternalLink('Safe', null, 'https://docs.example.test/help'),
                new InternalLink('Legacy unsafe', null, 'https://docs.example.test/help center')]);
            $document = new DraftDocument(1, 1, NodeKind::Menu, $key, 1, null, $body);
            $hash = $document->canonicalHash();
            $rows->save($this->siteA, $document,
                new DraftReceipt('main-menu', 'ru', 1, null, 'legacy-seed', $hash, $hash, false),
                $this->publisherA->principalId(), 0);
            self::assertSame($body->toArray(), $rows->readDraft($this->siteA, $key)->body->toArray());
            $rows->append($this->siteA, new Revision($revisionKey, 1, 1, NodeKind::Menu,
                $body, $this->publisherA->principalId(), 'legacy-fixture', $document->canonicalHash($revisionKey->label(NodeKind::Menu)),
                new \DateTimeImmutable), new ReferenceSet);

            return $revisionKey;
        });
        $historical = DB::table('cms_revisions')->where('node_id', 'main-menu')->get()->toJson();
        $this->asPublisherA(function () use ($legacyKey): void {
            self::assertSame('https://docs.example.test/help center', app(DocumentRows::class)->read($this->siteA, $legacyKey)->body->items[1]->href);
            foreach (['save', 'seal'] as $boundary) {
                try {
                    if ($boundary === 'seal') {
                        app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest('main-menu', 'ru', 1));
                    } else {
                        app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                            new DraftPatch('main-menu', 'ru', 1, $this->registry->releaseId, 'legacy-invalid', []));
                    }
                    self::fail('Unsafe historical URL must be repaired before '.$boundary);
                } catch (ContentException $e) {
                    self::assertSame('invalid_link_href', $e->errorCode);
                }
            }
        });
        try {
            $this->prepare([$home => ['ru' => $homeRevision], 'main-menu' => ['ru' => 1]]);
            self::fail('Preparation must validate historical URLs');
        } catch (PublicationException $e) {
            self::assertSame('invalid_link_href', $e->errorCode);
        }
        // Materialize a synthetic already-published BASE generation through Publication's storage owner.
        $candidate = $this->prepare([$home => ['ru' => $homeRevision]]);
        $this->asPublisherA(function () use ($candidate): void {
            $data = $candidate->manifest->toArray();
            $data['nodes']['main-menu']['ru'] = 1;
            $manifest = Manifest::fromArray($data);
            DB::transaction(function () use ($candidate, $manifest): void {
                $rows = app(GenerationRows::class);
                $rows->ensureHead($this->siteA);
                $rows->insertGeneration($this->siteA, $manifest, 'legacy-generation', str_repeat('1', 64),
                    $this->publisherA->principalId(), str_repeat('2', 64), (string) Str::uuid7(), new \DateTimeImmutable);
                $rows->insertRoutes($this->siteA, 1, $candidate->routeMap);
                self::assertTrue($rows->advance($this->siteA, new ExpectedHead(null), $manifest));
            });
        });
        $this->get('https://a.test/')->assertStatus(200)->assertSee('https://docs.example.test/help', false)
            ->assertDontSee('Legacy unsafe')->assertDontSee('help center', false);
        $this->edit('main-menu', fn ($ui) => $ui->call('discardDraft')->assertStatus(200));
        $this->edit('main-menu', fn ($ui) => $ui->call('selectMenuRevision', 1)
            ->assertSet('form.menuItems.1.href', 'https://docs.example.test/help center')
            ->call('setMenuItem', 1, 'href', 'https://docs.example.test/help-center')
            ->call('moveMenuItem', 1, -1)->call('save', 'legacy-repair')->assertStatus(200)->assertSet('status', 'accepted'));
        $newRevision = $this->seal('main-menu');
        self::assertSame(2, $newRevision);
        $this->publish($this->prepare(['main-menu' => ['ru' => $newRevision]], 1));
        $html = $this->get('https://a.test/')->assertStatus(200)->assertSee('href="https://docs.example.test/help-center"', false)
            ->assertSee('href="https://docs.example.test/help"', false)->getContent();
        self::assertLessThan(strpos($html, '>Safe</a>'), strpos($html, '>Legacy unsafe</a>'));
        self::assertSame($historical, DB::table('cms_revisions')->where('node_id', 'main-menu')->where('revision', 1)->get()->toJson());
        $this->assertCleanScopeTickets();
    }

    public function test_invalid_targets_dangerous_links_and_authorization_before_payload(): void
    {
        $id = $this->createPage('Home', 'home');
        $this->asPublisherA(fn () => app(CreateMenu::class)->handle($this->siteA, app(Viewer::class), 'ru'));
        foreach (['javascript:alert(1)', '//evil.test/', 'https://', 'https://user:password@evil.test/', "https://evil.test/\n"] as $href) {
            $before = $this->dbSnapshot();
            try {
                $this->asPublisherA(fn () => app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                    new DraftPatch('main-menu', 'ru', 1, $this->registry->releaseId, 'bad-link',
                        [['op' => 'set_menu_items', 'items' => [['label' => 'Bad', 'href' => $href]]]])));
                self::fail('Unsafe link must be rejected');
            } catch (ContentException $e) {
                self::assertSame('invalid_link_href', $e->errorCode);
            }
            self::assertSame($before, $this->dbSnapshot());
        }
        $this->asAdminA(fn () => app(RoleAdministration::class)->assign($this->publisherRoleId, $this->editorB));
        $foreign = $this->asEditorB(fn () => app(CreatePage::class)->handle($this->siteB, app(Viewer::class),
            fn () => ['operationKey' => 'foreign-page', 'title' => 'Foreign', 'slug' => 'foreign']));
        foreach ([['op' => 'set_page_metadata', 'parentId' => $foreign],
            ['op' => 'set_menu_items', 'items' => [['label' => 'Foreign', 'nodeId' => $foreign]]]] as $op) {
            $target = $op['op'] === 'set_menu_items' ? 'main-menu' : $id;
            $before = $this->dbSnapshot();
            try {
                $this->asPublisherA(fn () => app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                    new DraftPatch($target, 'ru', 1, $this->registry->releaseId, 'foreign', [$op])));
                self::fail('Unavailable target must be rejected');
            } catch (ContentException $e) {
                self::assertSame(404, $e->httpStatus);
            }
            self::assertSame($before, $this->dbSnapshot());
        }
        $this->flushSession();
        $this->patchJson('https://a.test/admin/content/drafts/'.$id, ['operations' => 'invalid'])->assertStatus(401);
        $this->patchJson('https://foreign.test/admin/content/drafts/'.$id, ['operations' => 'invalid'])->assertStatus(404);
        $this->post('https://a.test/admin/login', ['login_key' => 'publisher', 'password' => 'cred-p'])->assertStatus(302);
        $this->patchJson('https://b.test/admin/content/drafts/'.$id, ['operations' => 'invalid'])->assertStatus(401);
        $this->assertCleanScopeTickets();
    }

    public function test_preparation_rejects_cycles_dangling_menus_and_all_reserved_owners(): void
    {
        $a = $this->sealDocument('a', NodeKind::Page, new PageBody('b', 'a', [], ['main' => new Slot('main', [])]));
        $b = $this->sealDocument('b', NodeKind::Page, new PageBody('a', 'b', [], ['main' => new Slot('main', [])]));
        $badMenu = $this->sealDocument('bad-menu', NodeKind::Menu, new MenuBody([new InternalLink('Missing', 'foreign')]));
        $this->rejectPrepare('page_cycle', ['a' => ['ru' => $a->revision], 'b' => ['ru' => $b->revision]]);
        $this->rejectPrepare('dangling_menu_target', ['bad-menu' => ['ru' => $badMenu->revision]]);
        foreach (['admin', 'api', 'shop'] as $slug) {
            $page = $this->sealDocument('reserved-'.$slug, NodeKind::Page, new PageBody(null, $slug, [], ['main' => new Slot('main', [])]));
            // Store reserves /shop as a system prefix before the catalog subtree check.
            $this->rejectPrepare($slug === 'shop' && $this->profile !== 'store' ? 'reserved_subtree_conflict' : 'reserved_prefix_conflict',
                ['reserved-'.$slug => ['ru' => $page->revision]]);
        }
        // CompileRoutes is a public port too: a direct cyclic input must terminate with a reason.
        $this->asPublisherA(function () use ($a, $b): void {
            $rows = app(DocumentRows::class);
            try {
                app(CompileRoutes::class)->handle($this->siteA,
                    ['a' => ['ru' => $rows->read($this->siteA, $a)], 'b' => ['ru' => $rows->read($this->siteA, $b)]],
                    new RouteContributions(1, 'a.test'));
                self::fail('Direct route compilation must reject the cycle');
            } catch (PublicationException $e) {
                self::assertSame('page_cycle', $e->errorCode);
            }
        });
        $this->assertCleanScopeTickets();
    }

    private function rejectPrepare(string $code, array $revisions): void
    {
        $before = $this->dbSnapshot();
        try {
            $this->prepare($revisions);
            self::fail('Preparation must reject '.$code);
        } catch (PublicationException $e) {
            self::assertSame($code, $e->errorCode);
        }
        self::assertSame($before, $this->dbSnapshot());
    }

    public function test_two_installations_with_same_ids_and_paths_stay_isolated_in_one_process(): void
    {
        $originalDb = config('database.connections.pgsql.database');
        $otherDb = (string) getenv('T36_OTHER_DATABASE');
        self::assertNotSame('', $otherDb, 'Runner must supply a second disposable installation database');
        self::assertNotSame($originalDb, $otherDb);
        $originalTopology = file_get_contents($this->topology);
        $originalScope = $this->siteA;
        $originalPublisher = $this->publisherA;
        $binding = $originalScope->physical;
        // Both installations deliberately use identical Content IDs and routes.
        $first = $this->sealDocument('shared-home', NodeKind::Page,
            new PageBody(null, 'home', ['title' => 'Installation A'], ['main' => new Slot('main', [])]));
        $menu = $this->sealDocument('main-menu', NodeKind::Menu, new MenuBody([new InternalLink('Menu A', 'shared-home')]));
        $this->publish($this->prepare(['shared-home' => ['ru' => $first->revision], 'main-menu' => ['ru' => $menu->revision]]));
        $this->get('https://a.test/')->assertStatus(200)->assertSee('Menu A'); // Warm cache before switching.
        try {
            $this->flushSession();
            auth()->guard()->forgetUser();
            config(['database.connections.pgsql.database' => $otherDb]);
            DB::purge('pgsql');
            self::assertSame($otherDb, DB::selectOne('SELECT current_database() AS name')->name);
            $this->guard->resetPublicSchema(DB::connection('pgsql'), $otherDb);
            DB::purge('pgsql');
            // Provision the installation through its own CLI boot, before serving it in this process.
            // The active HTTP application's schema services belong to the first installation.
            $schema = new Process([PHP_BINARY, 'artisan', 'flexcms:schema', '--mode=apply', '--connection=pgsql',
                '--database='.$otherDb, '--profile='.$this->profile, '--json'], getcwd(), ['DB_DATABASE' => $otherDb]);
            $schema->setTimeout(120);
            self::assertSame(0, $schema->run(), $schema->getOutput().$schema->getErrorOutput());
            self::assertTrue(DB::connection('pgsql')->getSchemaBuilder()->hasTable('migrations'));
            app(SchemaMigrator::class)->migrateSets(['flexcms/content:tenant', 'flexcms/media-publication:tenant',
                'studio/pickup:tenant', 'flexcms/publication:tenant'], 'pgsql');
            $otherInstall = '00000000-0000-7000-8000-000000000099';
            $otherAccount = '00000000-0000-7000-8000-000000000098';
            app(DatabaseScopeControl::class)->register($otherAccount, $binding);
            $topology = json_decode($originalTopology, true, flags: JSON_THROW_ON_ERROR);
            $topology['installation'] = $otherInstall;
            $topology['appDatabase'] = $otherDb;
            $topology['channels'] = $this->profile === 'store'
                ? [self::SITE_A => ['storeId' => self::SITE_A, 'sellerId' => $otherAccount, 'channel' => 'retail']] : [];
            file_put_contents($this->topology, json_encode($topology, JSON_THROW_ON_ERROR));
            DB::table('dlv_installations')->insert(['installation_id' => $otherInstall, 'activation_id' => $otherInstall,
                'account_id' => $otherAccount, 'profile' => $this->profile, 'deployment_id' => $binding->deploymentId,
                'binding_id' => $binding->bindingId, 'binding_generation' => $binding->bindingGeneration,
                'account_incarnation' => $binding->accountIncarnation, 'restore_epoch' => $binding->restoreEpoch,
                'stage' => 'installing', 'desired_release' => 'b1', 'active_release' => 'b1']);
            // Use the real install port and real role administration, retaining physical verification.
            app()->instance('request', Request::create('https://c.test/'));
            VerifiedInstall::run(function ($install): void {
                $receipt = app(CreateFirstSite::class)->handle($install, new SiteSeed(self::SITE_A, 'c.test'));
                app(CreateFirstAdmin::class)->handle($install, new FirstAdminInput($receipt->key, 'admin-c', 'synthetic-c'));
            });
            DB::table('dlv_installations')->update(['stage' => 'ready']);
            $scope = app(ResolveSite::class)->handle(SiteInput::http(request()));
            $admin = app(SiteUserProvider::class)->member($scope, self::ADMIN, 1);
            auth()->guard()->setUser($admin);
            app(SiteExecution::class)->run($scope, Viewer::authenticated($scope), function () use ($admin): void {
                $roles = app(RoleAdministration::class);
                $role = $roles->create('publisher-c', 'Publisher C');
                foreach (['panel', 'preview', 'read', 'write', 'publish', 'field.title.read', 'field.title.write'] as $action) {
                    $roles->setScope($role, SitesModule::NODE, $action, Scope::Account);
                }
                $roles->assign($role, $admin);
            });
            $this->siteA = $scope;
            $this->publisherA = $admin;
            $second = $this->sealDocument('shared-home', NodeKind::Page,
                new PageBody(null, 'home', ['title' => 'Installation C'], ['main' => new Slot('main', [])]));
            $otherMenu = $this->sealDocument('main-menu', NodeKind::Menu, new MenuBody([new InternalLink('Menu C', 'shared-home')]));
            $this->publish($this->prepare(['shared-home' => ['ru' => $second->revision], 'main-menu' => ['ru' => $otherMenu->revision]]));
            $otherTopology = file_get_contents($this->topology);
            foreach ([false, true, false, true] as $other) {
                $this->flushSession();
                auth()->guard()->forgetUser();
                config(['database.connections.pgsql.database' => $other ? $otherDb : $originalDb]);
                DB::purge('pgsql');
                file_put_contents($this->topology, $other ? $otherTopology : $originalTopology);
                $host = $other ? 'c.test' : 'a.test';
                $label = $other ? 'C' : 'A';
                $wrong = $other ? 'A' : 'C';
                $this->get('https://'.$host.'/')->assertStatus(200)->assertSee('<title>Installation '.$label.'</title>', false)
                    ->assertSee('Menu '.$label)->assertDontSee('Menu '.$wrong)
                    ->assertSee('href="https://'.$host.'/"', false)->assertHeader('Content-Type', 'text/html; charset=UTF-8');
                $this->get('https://'.$host.'/api/v1/page?path=%2F', ['Accept' => 'application/json'])->assertStatus(200)
                    ->assertJsonPath('canonical', 'https://'.$host.'/')->assertJsonPath('pageId', 'shared-home');
                $this->get('https://'.($other ? 'a.test' : 'c.test').'/')->assertStatus(404);
                $this->assertCleanScopeTickets();
            }
        } finally {
            auth()->guard()->forgetUser();
            config(['database.connections.pgsql.database' => $originalDb]);
            DB::purge('pgsql');
            file_put_contents($this->topology, $originalTopology);
            $this->siteA = $originalScope;
            $this->publisherA = $originalPublisher;
        }
    }

    public function test_menu_creation_rollback_uses_real_postgres_and_leaves_no_tickets(): void
    {
        $armed = true;
        $failure = new \RuntimeException('t36-rollback');
        DB::listen(static function (QueryExecuted $event) use (&$armed, $failure): void {
            if ($armed && preg_match('/^\s*insert\s+into\s+"?cms_drafts"?\s/i', $event->sql) === 1) {
                $armed = false;
                self::assertTrue($event->connection->getPdo()->inTransaction());
                self::assertSame(1, $event->connection->table('cms_nodes')->where('node_id', 'main-menu')->count());
                self::assertSame(1, $event->connection->table('cms_drafts')->where('node_id', 'main-menu')->count());
                throw $failure;
            }
        });
        try {
            $this->asPublisherA(fn () => app(CreateMenu::class)->handle($this->siteA, app(Viewer::class), 'ru'));
            self::fail('Expected rollback');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        self::assertFalse($armed, 'The failure must occur after the real draft INSERT.');
        foreach (['cms_nodes', 'cms_drafts'] as $table) {
            $read = $this->readInFreshConnection($table, ['node_id' => 'main-menu']);
            self::assertNotSame($read['mainPid'], $read['pid']);
            self::assertSame([], $read['rows']);
        }
        $this->asPublisherA(fn () => app(CreateMenu::class)->handle($this->siteA, app(Viewer::class), 'ru'));
        self::assertSame(1, DB::table('cms_nodes')->where('node_id', 'main-menu')->count());
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
    }
}
