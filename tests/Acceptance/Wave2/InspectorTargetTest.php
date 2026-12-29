<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use CoreX\Context\Contracts\WorkScopeRunner;
use Dom\HTMLDocument;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\DraftVersion;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Content\Preview\PreviewSelection;
use FlexCMS\Content\Preview\ResolveSelection;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Blocks\OfferGrid\Definition;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class InspectorTargetTest extends PublicationTestCase
{
    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $sources = [
            new BlockPackageSource(
                (new ContentModule)->manifest(),
                $this->repoRoot.'/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/packages/studio-pickup',
                'Studio\\Pickup\\Blocks\\',
            ),
        ];

        if ($this->profile === 'store') {
            require_once $this->repoRoot.'/packages/storefront/blocks/OfferGrid/Definition.php';
            $sources[] = new BlockPackageSource(
                ModuleManifest::make('flexstore/storefront')->components([Definition::class]),
                $this->repoRoot.'/packages/storefront', 'FlexStore\\Storefront\\Blocks\\',
            );
        }

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: $this->profile === 'store' ? 'store' : 'studio',
            sources: $sources,
            themes: [
                $this->repoRoot.'/themes/agency',
                $this->repoRoot.'/themes/showcase',
            ],
            projects: [
                's1' => $this->repoRoot.'/projects/s1',
                self::SITE_A => $this->repoRoot.'/projects/s1',
            ],
            allowedRoots: [
                $this->repoRoot.'/packages/content',
                $this->repoRoot.'/packages/studio-pickup',
                ...($this->profile === 'store' ? [$this->repoRoot.'/packages/storefront'] : []),
                $this->repoRoot.'/themes',
                $this->repoRoot.'/projects',
            ],
            cacheFile: $outDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir.'/storage/framework/views',
            publicAssetsDir: $outDir.'/public/assets',
            themeply: [
                'commit' => $workspaceJson['themeon']['commit'],
                'lock' => $themeJson['lock'],
                'export' => './reset.css',
                'sourceSha256' => $themeJson['sha256'],
                'packageJsonPath' => $themeplyDir.'/package.json',
                'distDir' => $themeplyDir.'/dist',
                'variants' => $themeJson['variants'],
            ],
        );

        return (new CompileBlocks)->handle($inputs);
    }

    private function seedFixture(string $node = 'target', ?string $section = null, ?string $parent = null, ?string $slug = null): void
    {
        DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($node, $section, $parent, $slug): void {
            app(DocumentRows::class)->createNode($this->siteA, $node, NodeKind::Page);
            $placements = [];
            foreach (['one', 'two'] as $id) {
                $placements[] = new Placement($id, 'core.heading', 1, null, $section,
                    $section === null ? ['heading' => 'Identical'] : []);
            }
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch($node, 'ru', 0, 'b1', 'seed-'.$node, []),
                new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($this->siteA, $node, 'ru'), 0, null,
                    new PageBody($parent, $slug ?? $node, [], ['main' => new Slot('main', $placements)])));
        }));
    }

    private function section(): void
    {
        DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function (): void {
            app(DocumentRows::class)->createNode($this->siteA, 'shared', NodeKind::Section);
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('shared', 'ru', 0, 'b1', 'seed-shared', []),
                new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteA, 'shared', 'ru'), 0, null,
                    new SectionBody(['heading' => 'Shared'])));
        }));
    }

    private function draft(string $id = 'target'): DraftDocument
    {
        return app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, $id, 'ru'));
    }

    private function marker(EditPage $panel, string $instance = 'two'): string
    {
        foreach ($panel->selectionChoices as $ref => $label) {
            if (str_contains($label, ' · '.$instance.' · heading · ')) {
                return $ref;
            }
        }
        self::fail('Expected an explicit server-bound heading choice for '.$instance);
    }

    private function panel(): EditPage
    {
        $panel = app(EditPage::class);
        $panel->mount('target');
        $panel->preview();
        $panel->selectField($this->marker($panel));

        return $panel;
    }

    public function test_keyboard_selection_cancel_and_local_confirmation_on_real_livewire(): void
    {
        $this->asEditorA(function (): void {
            $this->seedFixture();
            $before = $this->dbSnapshot();
            $component = Livewire::test(EditPage::class, ['nodeId' => 'target']);
            $component->call('preview')->assertSee('Выбрать поле с клавиатуры');
            $ref = $this->marker($component->instance());
            $component->call('selectField', $ref)->assertSet('focusInstance', 'two')
                ->assertSeeHtml('data-selected-target="two.heading"')
                ->set('selectionValue', 'Chosen only')->call('prepareSelectedEdit', false)
                ->assertSee('Только выбранный экземпляр two.heading')->call('cancelSelectedEdit');
            self::assertSame($before, $this->dbSnapshot());
            $component->set('selectionValue', 'Chosen only')->call('prepareSelectedEdit', false)
                ->call('confirmSelectedEdit')->assertSet('selectedEdit', null);
            $items = $this->draft()->body->slots['main']->placements;
            self::assertSame('Identical', $items[0]->overrides['heading']);
            self::assertSame('Chosen only', $items[1]->overrides['heading']);
            self::assertSame(2, $this->draft()->version);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_shared_scope_can_be_cancelled_or_explicitly_confirmed(): void
    {
        $this->asEditorA(function (): void {
            $this->section();
            $this->seedFixture(section: 'shared');
            $this->seedFixture('other', 'shared');
            $panel = $this->panel();
            self::assertSame('shared', $panel->selectedTarget->layer);
            $before = $this->dbSnapshot();
            $panel->selectionValue = 'For both pages';
            $panel->prepareSelectedEdit(true);
            self::assertSame(['other', 'target'], $panel->selectedEdit['impact']['changedPages']);
            self::assertCount(4, $panel->selectedEdit['impact']['affectedPlacements']);
            $panel->cancelSelectedEdit();
            self::assertSame($before, $this->dbSnapshot());
            $panel->selectionValue = 'For both pages';
            $panel->prepareSelectedEdit(true);
            $panel->confirmSelectedEdit();
            self::assertSame('For both pages', $this->draft('shared')->body->values['heading']);
            self::assertSame(1, $this->draft()->version);
            self::assertSame(1, $this->draft('other')->version);
            self::assertSame([], $this->draft()->body->slots['main']->placements[1]->overrides);
            self::assertSame($before['pub_heads'], $this->dbSnapshot()['pub_heads']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_inherited_section_scope_survives_livewire_confirmation_round_trip(): void
    {
        $this->asEditorA(function (): void {
            $this->section();
            $this->seedFixture(section: 'shared');
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function (): void {
                app(DocumentRows::class)->createNode($this->siteA, 'inherited', NodeKind::Section);
                app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('inherited', 'ru', 0, 'b1', 'seed-inherited', []),
                    new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteA, 'inherited', 'ru'), 0, null,
                        new SectionBody(['preset' => 'shared'])));
            }));
            $this->seedFixture('downstream', 'inherited');
            $component = Livewire::test(EditPage::class, ['nodeId' => 'target']);
            $component->call('preview')->call('selectField', $this->marker($component->instance()))
                ->set('selectionValue', 'Inherited change')->call('prepareSelectedEdit', true);
            self::assertSame(['downstream', 'target'], $component->instance()->selectedEdit['impact']['changedPages']);
            $component->call('confirmSelectedEdit');
            self::assertSame('Inherited change', $this->draft('shared')->body->values['heading']);
            self::assertSame(1, $this->draft('inherited')->version);
            self::assertSame(1, $this->draft('downstream')->version);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_reorder_and_clone_invalidate_prepared_target_without_touching_neighbour(): void
    {
        $this->asEditorA(function (): void {
            $this->seedFixture();
            $panel = $this->panel();
            $panel->selectionValue = 'Must not land';
            $panel->prepareSelectedEdit();
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('target', 'ru', 1, 'b1', 'reorder-clone', [
                ['op' => 'copy', 'slot' => 'main', 'sourceInstance' => 'two', 'newInstance' => 'copy-two'],
                ['op' => 'reorder', 'slot' => 'main', 'order' => ['two', 'copy-two', 'one']],
            ]));
            $before = $this->draft()->canonicalJson();
            try {
                $panel->confirmSelectedEdit();
                self::fail('Old binding must fail');
            } catch (ContentException $e) {
                self::assertSame(409, $e->httpStatus);
            }
            self::assertSame($before, $this->draft()->canonicalJson());
            foreach ($this->draft()->body->slots['main']->placements as $placement) {
                self::assertSame('Identical', $placement->overrides['heading']);
            }
            $this->assertCleanScopeTickets();
        });
    }

    public function test_new_connected_page_invalidates_shared_scope_before_write(): void
    {
        $this->asEditorA(function (): void {
            $this->section();
            $this->seedFixture(section: 'shared');
            $panel = $this->panel();
            $panel->selectionValue = 'Stale scope';
            $panel->prepareSelectedEdit(true);
            $this->seedFixture('new-page', 'shared');
            $before = $this->dbSnapshot();
            try {
                $panel->confirmSelectedEdit();
                self::fail('New dependency must invalidate confirmation');
            } catch (ContentException $e) {
                self::assertSame(409, $e->httpStatus);
                self::assertSame('impact_changed', $e->errorCode);
            }
            self::assertSame($before, $this->dbSnapshot());
        });
    }

    public function test_foreign_session_hidden_placement_and_unbound_roots_have_no_writable_target(): void
    {
        $this->asEditorA(function (): void {
            $this->seedFixture();
            $ticket = app(IssuePreview::class)->handle($this->siteA, app(Viewer::class), new DraftVersion('target', 'ru', 1, 'agency'),
                sessionId: 'owner', hiddenInstances: ['two']);
            $resolver = app(ResolveSelection::class);
            foreach ($ticket->opaqueMarkers as $ref) {
                $target = $resolver->handle($this->siteA, app(Viewer::class), new PreviewSelection($ticket->token, $ref, 'owner'));
                self::assertSame('one', $target->instance);
            }
            self::assertFalse($resolver->handle($this->siteA, app(Viewer::class),
                new PreviewSelection($ticket->token, 'unbound:ambiguous_roots', 'owner'))->matched);
            try {
                $resolver->handle($this->siteA, app(Viewer::class), new PreviewSelection($ticket->token, $ticket->opaqueMarkers[0], 'foreign'));
                self::fail('Foreign session must be denied');
            } catch (ContentException $e) {
                self::assertSame(403, $e->httpStatus);
            }
            $this->assertCleanScopeTickets();
        });
    }

    public function test_registered_nested_target_changes_only_selected_child(): void
    {
        $this->asEditorA(function (): void {
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function (): void {
                app(DocumentRows::class)->createNode($this->siteA, 'target', NodeKind::Page);
                $groups = [];
                foreach (['one', 'two'] as $id) {
                    $groups[] = new Placement('group-'.$id, 'core.group', 1, null, null, [], [
                        'main' => new Slot('main', [new Placement($id, 'core.heading', 1, null, null, ['heading' => 'Identical'])]),
                    ]);
                }
                app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                    new DraftPatch('target', 'ru', 0, 'b1', 'nested-target', []),
                    new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($this->siteA, 'target', 'ru'), 0, null,
                        new PageBody(null, 'target', [], ['main' => new Slot('main', $groups)])));
            }));
            $component = Livewire::test(EditPage::class, ['nodeId' => 'target']);
            $component->call('preview');
            $ref = '';
            foreach ($component->instance()->selectionChoices as $marker => $label) {
                if (str_contains($label, 'group-two → two · heading')) {
                    $ref = $marker;
                }
            }
            self::assertNotSame('', $ref);
            $component->call('selectField', $ref)->set('selectionValue', 'Nested chosen')->call('prepareSelectedEdit')->call('confirmSelectedEdit');
            $groups = $this->draft()->body->slots['main']->placements;
            self::assertSame('Identical', $groups[0]->slots['main']->placements[0]->overrides['heading']);
            self::assertSame('Nested chosen', $groups[1]->slots['main']->placements[0]->overrides['heading']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_same_slug_pages_keep_distinct_confirmation_identities(): void
    {
        $this->asEditorA(function (): void {
            $this->section();
            $this->seedFixture('company');
            $this->seedFixture('support');
            $this->seedFixture('target', 'shared', 'company', 'contact');
            $this->seedFixture('other', 'shared', 'support', 'contact');
            $panel = $this->panel();
            $panel->selectionValue = 'Both contacts';
            $panel->prepareSelectedEdit(true);
            self::assertSame(['other', 'target'], $panel->selectedEdit['impact']['changedPages']);
            self::assertStringContainsString('[target]', $panel->renderView());
            self::assertStringContainsString('[other]', $panel->renderView());
            $panel->confirmSelectedEdit();
            self::assertSame('Both contacts', $this->draft('shared')->body->values['heading']);
        });
    }

    public function test_sealed_section_active_draft_change_invalidates_selection_before_prepare(): void
    {
        $this->asEditorA(function (): void {
            $this->section();
            app(SealRevision::class)->handle($this->siteA, app(Viewer::class),
                new SealRequest('shared', 'ru', 1));
            $this->seedFixture(section: 'shared');
            $panel = $this->panel();
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                new DraftPatch('shared', 'ru', $this->draft('shared')->version, 'b1', 'new-section-draft', [
                    ['op' => 'set_section_values', 'values' => ['heading' => 'B']],
                ]));
            $before = $this->dbSnapshot();
            $panel->selectionValue = 'C';
            try {
                $panel->prepareSelectedEdit(true);
                self::fail('Active section draft must invalidate preview');
            } catch (ContentException $e) {
                self::assertSame(409, $e->httpStatus);
            }
            self::assertSame($before, $this->dbSnapshot());
            self::assertSame('B', $this->draft('shared')->body->values['heading']);
        });
    }

    public function test_new_livewire_form_changes_survive_rejected_inspector_confirmation(): void
    {
        $this->asEditorA(function (): void {
            $this->seedFixture();
            $component = Livewire::test(EditPage::class, ['nodeId' => 'target']);
            $component->call('preview')->call('selectField', $this->marker($component->instance()))
                ->set('selectionValue', 'Prepared')->call('prepareSelectedEdit')
                ->call('setPageMetadata', 'title', 'New unsaved title');
            $before = $this->dbSnapshot();
            try {
                $component->call('confirmSelectedEdit');
                self::fail('New form changes must block confirmation');
            } catch (ContentException $e) {
                self::assertSame(409, $e->httpStatus);
            }
            self::assertTrue($component->instance()->hasUnsavedChanges);
            self::assertSame('New unsaved title', $component->instance()->form->toLivewire()['seo']['title']);
            self::assertSame($before, $this->dbSnapshot());
        });
    }

    public function test_two_server_sessions_of_same_editor_cannot_share_http_ticket(): void
    {
        $this->asEditorA(function (): void {
            $this->seedFixture();
        });
        auth()->guard()->setUser($this->editorA);
        $owner = str_repeat('a', 40);
        $foreign = str_repeat('b', 40);
        $http = function (string $method, string $url, array $payload, string $session): TestResponse {
            // Independent browser cookies, no special preview header. Exercise the real session middleware.
            $request = Request::create('https://a.test'.$url, $method, [],
                [config('session.cookie') => app('encrypter')->encrypt(CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey()).$session, false)],
                [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
            $previous = request();
            app()->instance('request', $request);
            try {
                return TestResponse::fromBaseResponse((clone app('router'))->dispatch($request));
            } finally {
                app()->instance('request', $previous);
            }
        };
        $editor = $http('GET', '/admin/content/editor/target', [], $owner)->assertStatus(200);
        $html = $editor->getContent();
        self::assertStringNotContainsString($owner, $html);
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $snapshots = [];
        foreach ($dom->getElementsByTagName('*') as $element) {
            if (! $element->hasAttribute('wire:snapshot')) {
                continue;
            }
            $snapshot = json_decode($element->getAttribute('wire:snapshot'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($snapshot['data']);
            self::assertArrayNotHasKey('sessionId', $snapshot['data']);
            self::assertStringNotContainsString($owner, json_encode($snapshot, JSON_THROW_ON_ERROR));
            $snapshots[] = $snapshot;
        }
        self::assertNotEmpty($snapshots, 'The real editor must dehydrate a Livewire snapshot');
        $ticket = $http('POST', '/admin/content/preview/target', ['version' => 1, 'theme' => 'agency'], $owner)->assertStatus(200)->json('token');
        $http('POST', '/admin/content/preview/select', ['ticket' => $ticket, 'marker' => 'unbound:test'], $foreign)->assertStatus(403);
        $http('GET', '/preview/'.$ticket, [], $foreign)->assertStatus(403);
        $http('GET', '/preview/'.$ticket, [], $owner)->assertStatus(200);
    }

    public function test_failure_after_actual_draft_update_rolls_back_and_closes_control_ticket(): void
    {
        $this->asEditorA(function (): void {
            $this->seedFixture();
            $panel = $this->panel();
            $panel->selectionValue = 'Interrupted';
            $panel->prepareSelectedEdit();
            $before = $this->draft()->canonicalJson();
            $armed = true;
            DB::listen(function (QueryExecuted $event) use (&$armed): void {
                if ($armed && str_contains(strtolower($event->sql), 'update cms_drafts')) {
                    $armed = false;
                    self::assertTrue($event->connection->getPdo()->inTransaction());
                    throw new \RuntimeException('t34-after-write');
                }
            });
            try {
                $panel->confirmSelectedEdit();
                self::fail('Expected interrupted PG write');
            } catch (\RuntimeException $e) {
                self::assertSame('t34-after-write', $e->getMessage());
            }
            self::assertFalse($armed, 'Probe must execute after the real UPDATE');
            DB::purge('pgsql');
            self::assertSame($before, $this->draft()->canonicalJson());
            self::assertContains('rolled-back', $this->assertCleanScopeTickets());
        });
    }
}
