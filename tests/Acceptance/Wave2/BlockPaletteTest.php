<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\CreatePage;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Editing\SharedSections;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Blocks\OfferGrid\Definition;
use FlexStore\Storefront\Queries\ListOffers;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class BlockPaletteTest extends PublicationTestCase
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

    private function page(string $name): string
    {
        return app(CreatePage::class)->handle($this->siteA, app(Viewer::class), fn () => [
            'operationKey' => 't33-'.$name, 'locale' => 'ru', 'title' => $name, 'slug' => $name,
        ]);
    }

    private function panel(string $id): EditPage
    {
        $panel = app(EditPage::class);
        $panel->mount($id);

        return $panel;
    }

    private function draft(string $id): DraftDocument
    {
        return app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, $id, 'ru'));
    }

    private function add(EditPage $panel, string $type, array $fields = [], ?string $section = null): string
    {
        $panel->addBlock('main', $type, $section);
        $items = $panel->form->slots['main'];
        $id = $items[array_key_last($items)]['instance'];
        foreach ($fields as $field => $value) {
            $panel->setLocalField($id, $field, $value);
        }

        return $id;
    }

    private function patchHttp(string $id, array $operations, string $host = 'a.test', string $body = ''): TestResponse
    {
        $request = Request::create('https://'.$host.'/admin/content/drafts/'.$id, 'PATCH', [], [], [],
            ['CONTENT_TYPE' => 'application/json'], $body !== '' ? $body : json_encode([
                'schemaRef' => $this->registry->releaseId, 'expectedVersion' => 1,
                'operationKey' => 'probe-'.bin2hex(random_bytes(5)), 'operations' => $operations,
            ], JSON_THROW_ON_ERROR));
        $previous = request();
        app()->instance('request', $request);
        try {
            return TestResponse::fromBaseResponse((clone app('router'))->dispatch($request));
        } finally {
            app()->instance('request', $previous);
        }
    }

    private function section(string $id, array $values = ['heading' => 'Original']): string
    {
        DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($id, $values): void {
            app(DocumentRows::class)->createNode($this->siteA, $id, NodeKind::Section);
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch($id, 'ru', 0, 'b1', 'seed-'.$id, []),
                new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteA, $id, 'ru'), 0, null, new SectionBody($values)));
        }));

        return $id;
    }

    // T33-R1-01: detach and explicit field/variant edits must survive one write.
    public function test_r2_detach_and_edit_use_one_save(): void
    {
        $this->asEditorA(function (): void {
            $section = $this->section('detach-section');
            $one = $this->page('detach-one');
            $two = $this->page('detach-two');
            foreach ([$one, $two] as $id) {
                $panel = $this->panel($id);
                $this->add($panel, 'core.heading', section: $section);
                $panel->save('link-'.$id);
            }
            $panel = $this->panel($one);
            $instance = $panel->form->slots['main'][0]['instance'];
            $version = $this->draft($one)->version;
            $panel->detachBlock('main', $instance);
            $panel->setLocalField($instance, 'heading', 'Local in one save');
            $panel->setVariant('main', $instance, 'default');
            $panel->save('detach-and-edit');
            self::assertSame('accepted', $panel->status);
            self::assertFalse($panel->hasUnsavedChanges);
            $saved = $this->draft($one);
            self::assertSame($version + 1, $saved->version);
            self::assertNull($saved->body->slots['main']->placements[0]->preset);
            self::assertSame('default', $saved->body->slots['main']->placements[0]->variant);
            self::assertSame('Local in one save', $this->panel($one)->form->slots['main'][0]['fields']['heading']['value']);
            self::assertSame('Original', $this->panel($two)->form->slots['main'][0]['fields']['heading']['value']);
            self::assertSame(['heading' => 'Original'], $this->draft($section)->body->values);
            $this->assertCleanScopeTickets();
        });
    }

    // T33-R1-02: clicking detach cannot refresh the version the user saw.
    public function test_r2_detach_keeps_opened_section_version(): void
    {
        $this->asEditorA(function (): void {
            $section = $this->section('stale-section');
            $id = $this->page('stale-detach');
            $panel = $this->panel($id);
            $this->add($panel, 'core.heading', section: $section);
            $panel->save('link-stale');
            $panel = $this->panel($id);
            self::assertSame('d1', $panel->form->slots['main'][0]['sectionVersion']);
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch($section, 'ru', 1, 'b1', 'section-d2', [
                ['op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Unseen d2'],
            ]));
            $before = $this->draft($id)->canonicalJson();
            $instance = $panel->form->slots['main'][0]['instance'];
            $panel->detachBlock('main', $instance);
            self::assertSame('d1', $panel->form->slots['main'][0]['expectedSectionVersion']);
            try {
                $panel->save('stale-detach');
                self::fail('Must reject unseen section');
            } catch (ContentException $error) {
                self::assertSame(409, $error->httpStatus);
                self::assertSame('stale_section', $error->errorCode);
            }
            self::assertSame('stale', $panel->status);
            self::assertTrue($panel->hasUnsavedChanges);
            self::assertSame($before, $this->draft($id)->canonicalJson());
            $this->assertCleanScopeTickets();
        });
    }

    // T33-R1-03: HTTP IDs are request aliases, including references in later operations.
    public function test_r2_http_allocates_ids_and_preserves_operation_references(): void
    {
        $this->asEditorA(function (): void {
            $id = $this->page('http-ids');
            $body = json_encode(['schemaRef' => $this->registry->releaseId, 'expectedVersion' => 1, 'operationKey' => 'http-allocate',
                'operations' => [
                    ['op' => 'add', 'slot' => 'main', 'instance' => 'client-add', 'type' => 'core.text', 'overrides' => ['text' => 'Original']],
                    ['op' => 'copy', 'slot' => 'main', 'sourceInstance' => 'client-add', 'newInstance' => 'client-copy'],
                    ['op' => 'set_field', 'instance' => 'client-copy', 'fieldId' => 'text', 'value' => 'Copy'],
                    ['op' => 'reorder', 'slot' => 'main', 'order' => ['client-copy', 'client-add']],
                ]], JSON_THROW_ON_ERROR);
            $receipt = $this->patchHttp($id, [], body: $body)->assertStatus(200)->json();
            $saved = $this->draft($id);
            $items = $saved->body->slots['main']->placements;
            self::assertSame(['Copy', 'Original'], array_map(fn (Placement $p) => $p->overrides['text'], $items));
            self::assertNotSame($items[0]->instance, $items[1]->instance);
            foreach ($items as $item) {
                self::assertStringStartsWith('core-text-', $item->instance);
            }
            $this->patchHttp($id, [], body: $body)->assertStatus(200)->assertJson(array_replace($receipt, ['replayed' => true]));
            self::assertSame($saved->canonicalJson(), $this->draft($id)->canonicalJson());

            $extra = ['core.group' => ['key' => 'core.group', 'schemaVersion' => 1, 'allowedSlots' => ['main'],
                'childSlots' => ['main'], 'allowedVariants' => ['default'], 'fields' => []]];
            $rows = app(DocumentRows::class);
            $saver = new SaveDraft($rows, new ValidateDocument($this->registry, extraBlockSchemas: $extra),
                new PageDraftMapper($this->registry, extraBlockSchemas: $extra), $this->registry);
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($rows, $saver): void {
                $rows->createNode($this->siteA, 'http-nested', NodeKind::Page);
                $saver->handle($this->siteA, app(Viewer::class), new DraftPatch('http-nested', 'ru', 0, 'b1', 'http-nested-seed', []),
                    new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($this->siteA, 'http-nested', 'ru'), 0, null,
                        new PageBody(null, 'http-nested', [], ['main' => new Slot('main', [
                            new Placement('http-parent', 'core.group', 1, null, null, [], [
                                'main' => new Slot('main', [new Placement('http-child', 'core.text', 1, null, null, ['text' => 'Child original'])]),
                            ]),
                        ])])));
            }));
            $ordinarySaver = app(SaveDraft::class);
            app()->instance(SaveDraft::class, $saver);
            try {
                $this->patchHttp('http-nested', [
                    ['op' => 'copy', 'slot' => 'main', 'sourceInstance' => 'http-parent', 'newInstance' => 'client-parent',
                        'childInstanceMap' => ['http-child' => 'client-child']],
                    ['op' => 'set_field', 'instance' => 'client-child', 'fieldId' => 'text', 'value' => 'Child copy'],
                ])->assertStatus(200);
            } finally {
                app()->instance(SaveDraft::class, $ordinarySaver);
            }
            $items = $this->draft('http-nested')->body->slots['main']->placements;
            self::assertSame('Child original', $items[0]->slots['main']->placements[0]->overrides['text']);
            self::assertSame('Child copy', $items[1]->slots['main']->placements[0]->overrides['text']);
            self::assertNotSame('client-parent', $items[1]->instance);
            self::assertNotSame('client-child', $items[1]->slots['main']->placements[0]->instance);
            self::assertNotSame($items[0]->instance, $items[1]->instance);
            self::assertNotSame($items[0]->slots['main']->placements[0]->instance, $items[1]->slots['main']->placements[0]->instance);
            $this->assertCleanScopeTickets();
        });
    }

    // T33-R1-04: a sealed revision must not hide the current draft's graph edge.
    public function test_r2_sealed_section_draft_cycle_is_rejected(): void
    {
        $this->asEditorA(function (): void {
            $this->section('sealed-a');
            $this->section('sealed-b');
            app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest('sealed-a', 'ru', expectedDraftVersion: 1));
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('sealed-a', 'ru', 1, 'b1', 'sealed-a-to-b', [
                ['op' => 'set_section_values', 'values' => ['preset' => 'sealed-b']],
            ]));
            $reader = app(SharedSections::class);
            self::assertSame('w1', $reader->require($this->siteA, app(Viewer::class), 'ru', 'sealed-a')['sealed-a']['version']);
            $before = $this->draft('sealed-b')->canonicalJson();
            $operations = [['op' => 'set_section_values', 'values' => ['preset' => 'sealed-a']]];
            $this->patchHttp('sealed-b', $operations)->assertStatus(422)->assertJsonPath('code', 'section_cycle');
            try {
                app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('sealed-b', 'ru', 1, 'b1', 'sealed-b-to-a', $operations));
                self::fail('Sealed revision must not conceal a draft cycle');
            } catch (ContentException $error) {
                self::assertSame('section_cycle', $error->errorCode);
            }
            self::assertSame($before, $this->draft('sealed-b')->canonicalJson());
            // With no active A draft, the graph legitimately falls back to sealed w1.
            app(SaveDraft::class)->discardDraft($this->siteA, app(Viewer::class), new DocumentKey($this->siteA, 'sealed-a', 'ru'), 2);
            $this->patchHttp('sealed-b', $operations)->assertStatus(200);
            self::assertSame('sealed-a', $this->draft('sealed-b')->body->values['preset']);
            $this->assertCleanScopeTickets();
        });
    }

    // T33-R2-01: readers still follow A:w1 after A:d3 removes its edge to B.
    public function test_r2_sealed_section_read_cycle_is_rejected(): void
    {
        $this->asEditorA(function (): void {
            $this->section('read-a');
            $this->section('read-b');
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('read-a', 'ru', 1, 'b1', 'read-a-to-b', [
                ['op' => 'set_section_values', 'values' => ['preset' => 'read-b']],
            ]));
            app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest('read-a', 'ru', expectedDraftVersion: 2));
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('read-a', 'ru', 2, 'b1', 'read-a-unlink', [
                ['op' => 'unset_section_field', 'fieldId' => 'preset'],
            ]));
            self::assertSame(3, $this->draft('read-a')->version);
            self::assertArrayNotHasKey('preset', $this->draft('read-a')->body->values);
            $reader = app(SharedSections::class);
            self::assertSame('read-b', $reader->require($this->siteA, app(Viewer::class), 'ru', 'read-a')['read-a']['values']['preset']);
            self::assertSame(0, app(DocumentRows::class)->latestRevisionNumber($this->siteA, new DocumentKey($this->siteA, 'read-b', 'ru')));
            $id = $this->page('read-cycle');
            $panel = $this->panel($id);
            $this->add($panel, 'core.heading', section: 'read-b');
            $panel->save('read-cycle-page');
            $before = $this->draft('read-b')->canonicalJson();
            $operations = [['op' => 'set_section_values', 'values' => ['preset' => 'read-a']]];
            $this->patchHttp('read-b', $operations)->assertStatus(422)->assertJsonPath('code', 'section_cycle');
            try {
                app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('read-b', 'ru', 1, 'b1', 'read-b-to-a', $operations));
                self::fail('Sealed read graph must not become cyclic');
            } catch (ContentException $error) {
                self::assertSame(422, $error->httpStatus);
                self::assertSame('section_cycle', $error->errorCode);
            }
            self::assertSame(1, $this->draft('read-b')->version);
            self::assertSame($before, $this->draft('read-b')->canonicalJson());
            self::assertSame('d1', $reader->all($this->siteA, app(Viewer::class), 'ru')['read-b']['version']);
            $opened = $this->panel($id);
            self::assertSame('Original', $opened->form->slots['main'][0]['fields']['heading']['value']);
            $opened->preview();
            self::assertStringContainsString('Original', $opened->activePreview->html);
            $this->assertCleanScopeTickets();
        });
    }

    // T33-R1-05: the same descriptor compatibility rule applies to all three entry points.
    public function test_r2_incompatible_section_rejected_by_panel_http_and_command(): void
    {
        $this->asEditorA(function (): void {
            $section = $this->section('heading-only');
            $id = $this->page('incompatible');
            $before = $this->draft($id)->canonicalJson();
            try {
                $this->add($this->panel($id), 'core.text', ['text' => 'Local'], $section);
                self::fail('Panel must reject');
            } catch (ContentException $error) {
                self::assertSame('incompatible_section', $error->errorCode);
            }
            $operations = [['op' => 'add', 'slot' => 'main', 'instance' => 'incompatible-id', 'type' => 'core.text',
                'preset' => $section, 'overrides' => ['text' => 'Local']]];
            $this->patchHttp($id, $operations)->assertStatus(422)->assertJsonPath('code', 'incompatible_section');
            try {
                app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch($id, 'ru', 1, 'b1', 'direct-incompatible', $operations));
                self::fail('Command must reject');
            } catch (ContentException $error) {
                self::assertSame('incompatible_section', $error->errorCode);
            }
            self::assertSame($before, $this->draft($id)->canonicalJson());
            $this->assertCleanScopeTickets();
        });
    }

    // T33-R1-06: reconstruct an exact receipt from the stored document, independent of mutable sections.
    public function test_r2_http_replay_of_inherited_required_field_is_stable(): void
    {
        $this->asEditorA(function (): void {
            $section = $this->section('replay-section');
            $id = $this->page('replay-inherited');
            $body = json_encode(['schemaRef' => $this->registry->releaseId, 'expectedVersion' => 1, 'operationKey' => 'inherit-replay',
                'operations' => [['op' => 'add', 'slot' => 'main', 'instance' => 'inherited-alias', 'type' => 'core.heading', 'preset' => $section]]], JSON_THROW_ON_ERROR);
            $receipt = $this->patchHttp($id, [], body: $body)->assertStatus(200)->json();
            $before = $this->draft($id)->canonicalJson();
            self::assertSame([], $this->draft($id)->body->slots['main']->placements[0]->overrides);
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch($section, 'ru', 1, 'b1', 'replay-section-d2', [
                ['op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Changed after receipt'],
            ]));
            $replay = $this->patchHttp($id, [], body: $body)->assertStatus(200)->json();
            self::assertSame(array_replace($receipt, ['replayed' => true]), $replay);
            self::assertSame($before, $this->draft($id)->canonicalJson());
            $this->assertCleanScopeTickets();
        });
    }

    // T33-R1-07: disable copying pending sources and reject a forged panel action before saving.
    public function test_r2_panel_rejects_copy_of_unsaved_source(): void
    {
        $this->asEditorA(function (): void {
            $id = $this->page('pending-copy');
            $panel = $this->panel($id);
            $pending = $this->add($panel, 'core.text', ['text' => 'Unsaved']);
            $before = $this->draft($id)->canonicalJson();
            self::assertStringContainsString('Сохраните блок перед копированием', $panel->renderView());
            try {
                $panel->copyBlock('main', $pending);
                self::fail('Pending source must be rejected');
            } catch (ContentException $error) {
                self::assertSame(422, $error->httpStatus);
                self::assertSame('unsaved_source', $error->errorCode);
            }
            self::assertCount(1, $panel->form->slots['main']);
            self::assertSame($before, $this->draft($id)->canonicalJson());
            $slots = $panel->form->slots;
            $slots['main'][0]['action'] = 'keep';
            $panel->form = $panel->form->withSlots($slots);
            try {
                $panel->copyBlock('main', $pending);
                self::fail('Forged action must not make a pending source saved');
            } catch (ContentException $error) {
                self::assertSame('unsaved_source', $error->errorCode);
            }
            $slots['main'][0]['action'] = 'add';
            $panel->form = $panel->form->withSlots($slots);
            $panel->save('pending-save');
            self::assertSame('accepted', $panel->status);
            $savedId = $panel->form->slots['main'][0]['instance'];
            $panel->copyBlock('main', $savedId);
            $panel->save('saved-copy');
            self::assertCount(2, $this->draft($id)->body->slots['main']->placements);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_empty_slot_uses_registered_palette(): void
    {
        $this->asEditorA(function (): void {
            $id = $this->page('empty');
            Livewire::test(EditPage::class, ['nodeId' => $id])->assertStatus(200)
                ->assertSeeHtml('data-add-type="core.heading"')->assertSeeHtml('data-add-type="core.text"')
                ->assertSeeHtml('data-add-type="core.image"')->assertSeeHtml('data-add-type="core.link"');
            $panel = $this->panel($id);
            self::assertSame([], $panel->form->slots['main']);
            self::assertSame($this->profile === 'store', isset($panel->blockPalette('main')['store.offer-grid']));
            self::assertSame([], $panel->blockPalette('undeclared'));
        });
    }

    public function test_typed_fields_reorder_copy_and_preview_survive_reopen(): void
    {
        $this->asEditorA(function (): void {
            $id = $this->page('built');
            $panel = $this->panel($id);
            $this->add($panel, 'core.heading', ['heading' => 'Заголовок']);
            $this->add($panel, 'core.text', ['text' => 'Синтетический текст']);
            $this->add($panel, 'core.image', ['image' => ['fileRef' => 'synthetic-t33-image', 'alt' => 'Синтетическое изображение', 'decorative' => false]]);
            $link = $this->add($panel, 'core.link');
            $panel->setLinkField($link, 'link', 'label', 'Подробнее');
            $panel->setLinkField($link, 'link', 'href', 'https://example.invalid/info');
            $panel->moveBlock('main', $link, -3);
            $panel->save('built-save');
            self::assertSame('accepted', $panel->status);
            $saved = $this->draft($id);
            self::assertSame(['core.link', 'core.heading', 'core.text', 'core.image'],
                array_map(fn (Placement $p) => $p->type, $saved->body->slots['main']->placements));
            $ids = array_map(fn (Placement $p) => $p->instance, $saved->body->slots['main']->placements);
            self::assertCount(4, array_unique($ids));
            foreach ($ids as $instance) {
                self::assertStringNotContainsString('pending', $instance);
            }
            $panel = $this->panel($id);
            $panel->copyBlock('main', $ids[2]);
            $panel->save('copy-save');
            $copy = $panel->form->slots['main'][3]['instance'];
            $panel->setLocalField($copy, 'text', 'Изменена только копия');
            $panel->save('copy-edit');
            self::assertSame('Синтетический текст', $this->draft($id)->body->slots['main']->placements[2]->overrides['text']);
            $panel = $this->panel($id);
            $panel->preview();
            self::assertStringContainsString('Заголовок', $panel->activePreview->html);
            self::assertStringContainsString('Синтетический текст', $panel->activePreview->html);
            self::assertStringContainsString('Изменена только копия', $panel->activePreview->html);
            self::assertStringContainsString('https://example.invalid/info', $panel->activePreview->html);
            self::assertStringContainsString('data-image-ref="synthetic-t33-image"', $panel->activePreview->html);
            self::assertStringContainsString('data-image-picker=', $panel->renderView());
            $this->assertCleanScopeTickets();
        });
    }

    public function test_shared_section_on_two_pages_detach_cancel_and_revision_remain_independent(): void
    {
        $this->asEditorA(function (): void {
            $one = $this->page('one');
            $two = $this->page('two');
            $panel = $this->panel($one);
            $this->add($panel, 'core.heading', ['heading' => 'Общий заголовок']);
            $panel->save('seed-heading');
            $source = $panel->form->slots['main'][0]['instance'];
            $panel->createSharedSection('main', $source);
            $section = array_key_first($panel->availableSections());
            self::assertStringStartsWith('section-', $section);
            $panel->removeBlock('main', $source);
            $this->add($panel, 'core.heading', section: $section);
            $panel->save('link-one');
            $other = $this->panel($two);
            $this->add($other, 'core.heading', section: $section);
            $other->save('link-two');
            foreach ([$one, $two] as $page) {
                $opened = $this->panel($page);
                self::assertSame('inherit', $opened->form->slots['main'][0]['fields']['heading']['mode']);
                self::assertSame('Общий заголовок', $opened->form->slots['main'][0]['fields']['heading']['value']);
                self::assertSame([], $this->draft($page)->body->slots['main']->placements[0]->overrides);
                $opened->preview();
                self::assertStringContainsString('Общий заголовок', $opened->activePreview->html);
            }
            $key = app(SealRevision::class)->handle($this->siteA, app(Viewer::class),
                new SealRequest($one, 'ru', expectedDraftVersion: $this->draft($one)->version),
                sharedSections: app(SharedSections::class)->all($this->siteA, app(Viewer::class), 'ru'));
            $revisionHash = app(DocumentRows::class)->read($this->siteA, $key)->documentHash;
            $panel = $this->panel($one);
            $instance = $panel->form->slots['main'][0]['instance'];
            $panel->detachBlock('main', $instance);
            $panel->discardUnsaved();
            self::assertSame($section, $panel->form->slots['main'][0]['preset']);
            $panel->detachBlock('main', $instance);
            $panel->save('detach');
            self::assertNull($this->draft($one)->body->slots['main']->placements[0]->preset);
            $panel->setLocalField($instance, 'heading', 'Локальная копия');
            $panel->save('detached-edit');
            $panel->removeBlock('main', $instance);
            $panel->save('remove-placement');
            self::assertSame([], $this->draft($one)->body->slots['main']->placements);
            self::assertSame($section, $this->draft($two)->body->slots['main']->placements[0]->preset);
            self::assertSame('Общий заголовок', $this->panel($two)->form->slots['main'][0]['fields']['heading']['value']);
            self::assertSame($revisionHash, app(DocumentRows::class)->read($this->siteA, $key)->documentHash);
            self::assertSame('Общий заголовок', app(SharedSections::class)->all($this->siteA, app(Viewer::class), 'ru')[$section]['values']['heading']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_nested_copy_allocates_every_id_and_keeps_source(): void
    {
        $this->asEditorA(function (): void {
            $extra = ['core.group' => ['key' => 'core.group', 'schemaVersion' => 1, 'allowedSlots' => ['main'],
                'childSlots' => ['main'], 'allowedVariants' => ['default'], 'fields' => []]];
            $rows = app(DocumentRows::class);
            $mapper = new PageDraftMapper($this->registry, extraBlockSchemas: $extra);
            $saver = new SaveDraft($rows, new ValidateDocument($this->registry, extraBlockSchemas: $extra), $mapper, $this->registry);
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($rows, $saver): void {
                $rows->createNode($this->siteA, 'nested', NodeKind::Page);
                $initial = new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($this->siteA, 'nested', 'ru'), 0, null,
                    new PageBody(null, 'nested', [], ['main' => new Slot('main', [
                        new Placement('group-1', 'core.group', 1, null, null, [], [
                            'main' => new Slot('main', [new Placement('child-1', 'core.text', 1, null, null, ['text' => 'Original'])]),
                        ]),
                    ])]));
                $saver->handle($this->siteA, app(Viewer::class), new DraftPatch('nested', 'ru', 0, 'b1', 'seed-nested', []), $initial);
            }));
            $panel = new EditPage($rows, $mapper, $saver);
            $panel->mount('nested');
            $panel->copyBlock('main', 'group-1');
            $panel->save('copy-nested');
            $copy = $this->draft('nested')->body->slots['main']->placements[1];
            $child = $copy->slots['main']->placements[0];
            self::assertNotSame('group-1', $copy->instance);
            self::assertNotSame('child-1', $child->instance);
            $panel->setLocalField($child->instance, 'text', 'Copy only');
            $panel->save('edit-nested');
            $items = $this->draft('nested')->body->slots['main']->placements;
            self::assertSame('Original', $items[0]->slots['main']->placements[0]->overrides['text']);
            self::assertSame('Copy only', $items[1]->slots['main']->placements[0]->overrides['text']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_explicit_null_and_inheritance_remain_different_and_revocation_wins(): void
    {
        $this->asEditorA(function (): void {
            $id = $this->page('sparse');
            $panel = $this->panel($id);
            $this->add($panel, 'core.image');
            $panel->save('inherit-image');
            self::assertSame([], $this->draft($id)->body->slots['main']->placements[0]->overrides);
            $instance = $panel->form->slots['main'][0]['instance'];
            $panel->setLocalField($instance, 'image', null, 'explicit_null');
            $panel->save('null-image');
            self::assertSame(['image' => null], $this->draft($id)->body->slots['main']->placements[0]->overrides);
            self::assertSame('explicit_null', $this->panel($id)->form->slots['main'][0]['fields']['image']['mode']);
            app(RoleAdministration::class)->setScope($this->editorRoleId, SitesModule::NODE, 'write', Scope::None);
            $before = $this->draft($id)->canonicalJson();
            $this->patchHttp($id, [], body: '{')->assertStatus(403);
            try {
                $panel->addBlock('missing', 'unknown');
                self::fail('Revoked action');
            } catch (ContentException $error) {
                self::assertSame(403, $error->httpStatus);
            }
            self::assertSame($before, $this->draft($id)->canonicalJson());
            $this->assertCleanScopeTickets();
        });
    }

    public function test_direct_and_http_reject_bad_type_slot_field_markup_and_foreign_section_atomically(): void
    {
        $this->asAdminA(fn () => app(RoleAdministration::class)->assign($this->editorRoleId, $this->editorB));
        $foreign = $this->asEditorB(function (): string {
            $id = 'foreign-section';
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($id): void {
                app(DocumentRows::class)->createNode($this->siteB, $id, NodeKind::Section);
                app(SaveDraft::class)->handle($this->siteB, app(Viewer::class),
                    new DraftPatch($id, 'ru', 0, 'b1', 'foreign', []),
                    new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteB, $id, 'ru'), 0, null, new SectionBody(['heading' => 'Чужая'])));
            }));

            return $id;
        });
        $this->asEditorA(function () use ($foreign): void {
            $id = $this->page('negative');
            $before = $this->draft($id)->canonicalJson();
            $valid = ['op' => 'add', 'slot' => 'main', 'instance' => 'server-probe', 'type' => 'core.heading', 'overrides' => ['heading' => 'Safe']];
            foreach ([['type' => 'core.disabled'], ['slot' => 'sidebar'], ['overrides' => ['php' => 'x']],
                ['overrides' => ['heading' => '<b>markup</b>']], ['overrides' => ['heading' => '{{ 7 * 7 }}']],
                ['overrides' => ['heading' => '@include("unsafe")']], ['overrides' => ['heading' => '<?php echo 1;']], ['overrides' => ['heading' => 3]],
                ['preset' => $foreign], ['preset' => 'missing'], ['variant' => 'disabled']] as $bad) {
                $op = array_replace($valid, $bad);
                $this->patchHttp($id, [$op])->assertStatus(422);
                try {
                    app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch($id, 'ru', 1, 'b1',
                        'direct-'.bin2hex(random_bytes(5)), [$op]));
                    self::fail('Direct write must reject the same input');
                } catch (ContentException $error) {
                    self::assertSame(422, $error->httpStatus);
                }
                self::assertSame($before, $this->draft($id)->canonicalJson());
                $this->assertCleanScopeTickets();
            }
        });
    }

    public function test_http_checks_auth_domain_and_site_before_payload(): void
    {
        $id = $this->asEditorA(fn () => $this->page('boundary'));
        auth()->guard()->forgetUser();
        $this->patchHttp($id, [], body: '{')->assertStatus(401);
        auth()->guard()->setUser($this->editorB);
        $this->patchHttp($id, [], body: '{')->assertStatus(403);
        auth()->guard()->setUser($this->editorA);
        $this->patchHttp($id, [], 'unknown.test', '{')->assertStatus(404);
        $this->patchHttp($id, [], body: '{')->assertStatus(422);
        $this->assertCleanScopeTickets();
    }

    public function test_recursive_section_is_rejected_before_fixation(): void
    {
        $this->asEditorA(function (): void {
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function (): void {
                foreach (['sec-a', 'sec-b'] as $id) {
                    app(DocumentRows::class)->createNode($this->siteA, $id, NodeKind::Section);
                    app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch($id, 'ru', 0, 'b1', 'seed-'.$id, []),
                        new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteA, $id, 'ru'), 0, null, new SectionBody(['heading' => 'Shared'])));
                }
            }));
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('sec-a', 'ru', 1, 'b1', 'a-to-b', [
                ['op' => 'set_section_values', 'values' => ['preset' => 'sec-b']],
            ]));
            $before = $this->draft('sec-b')->canonicalJson();
            $operations = [['op' => 'set_section_values', 'values' => ['preset' => 'sec-a']]];
            $this->patchHttp('sec-b', $operations)->assertStatus(422);
            try {
                app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                    new DraftPatch('sec-b', 'ru', 1, 'b1', 'direct-cycle', $operations));
                self::fail('Direct write must reject the section cycle');
            } catch (ContentException $error) {
                self::assertSame(422, $error->httpStatus);
                self::assertSame('section_cycle', $error->errorCode);
            }
            self::assertSame($before, $this->draft('sec-b')->canonicalJson());
            $this->assertCleanScopeTickets();
        });
    }

    public function test_failure_after_section_node_insert_really_rolls_back_on_pg17(): void
    {
        $this->asEditorA(function (): void {
            $id = $this->page('rollback');
            $panel = $this->panel($id);
            $this->add($panel, 'core.heading', ['heading' => 'Source']);
            $panel->save('source');
            $before = DB::table('cms_nodes')->count();
            $armed = true;
            DB::listen(function (QueryExecuted $event) use (&$armed): void {
                if ($armed && str_contains($event->sql, 'insert into "cms_nodes"')) {
                    $armed = false;
                    self::assertTrue($event->connection->getPdo()->inTransaction());
                    throw new \RuntimeException('T33 interruption');
                }
            });
            try {
                $panel->createSharedSection('main', $panel->form->slots['main'][0]['instance']);
                self::fail('Expected interrupted creation');
            } catch (\RuntimeException $error) {
                self::assertSame('T33 interruption', $error->getMessage());
            }
            DB::purge('pgsql');
            self::assertSame($before, DB::table('cms_nodes')->count());
            self::assertSame([], app(DocumentRows::class)->sectionIds($this->siteA));
            self::assertContains('rolled-back', $this->assertCleanScopeTickets());
        });
    }

    public function test_store_grid_uses_registered_schema_and_cms_has_no_store_dependency(): void
    {
        $this->asEditorA(function (): void {
            $id = $this->page('store-palette');
            $panel = $this->panel($id);
            if ($this->profile === 'store') {
                $instance = $this->add($panel, 'store.offer-grid');
                $panel->setLocalField($instance, 'limit', '3');
                $panel->save('grid');
                self::assertSame(3, $this->draft($id)->body->slots['main']->placements[0]->overrides['limit']);
            } else {
                self::assertFalse(class_exists(ListOffers::class));
                try {
                    $panel->addBlock('main', 'store.offer-grid');
                    self::fail('Disabled block');
                } catch (ContentException $error) {
                    self::assertSame(422, $error->httpStatus);
                }
            }
            $this->assertCleanScopeTickets();
        });
    }
}
