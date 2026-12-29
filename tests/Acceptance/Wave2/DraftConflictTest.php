<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use CoreX\Access\Roles\RoleAdministration;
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
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Blocks\OfferGrid\Definition;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class DraftConflictTest extends PublicationTestCase
{
    // The publication fixture only registers text-media. Use the production content manifest for mixed consumers.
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

    private function seedDraft(string $node, PageBody|SectionBody $body): void
    {
        $this->asPublisherA(function () use ($node, $body): void {
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($node, $body): void {
                $kind = $body instanceof SectionBody ? NodeKind::Section : NodeKind::Page;
                app(DocumentRows::class)->createNode($this->siteA, $node, $kind);
                app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                    new DraftPatch($node, 'ru', 0, 'b1', 'seed-'.$node, []),
                    new DraftDocument(1, 1, $kind, new DocumentKey($this->siteA, $node, 'ru'), 0, null, $body));
            }));
        });
    }

    private function draft(string $node = 'delivery'): DraftDocument
    {
        return app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, $node, 'ru'));
    }

    private function tab(string $node = 'delivery'): EditPage
    {
        return $this->asEditorA(function () use ($node): EditPage {
            $panel = app(EditPage::class);
            $panel->mount($node);

            return $panel;
        });
    }

    private function win(string $value = 'Winner'): void
    {
        $this->asPublisherA(function () use ($value): void {
            $panel = app(EditPage::class);
            $panel->mount('delivery');
            $panel->setLocalField('intro-2', 'heading', $value);
            $panel->save();
            self::assertSame('accepted', $panel->status);
        });
    }

    private function write(string $node, array $operations): void
    {
        $this->asPublisherA(function () use ($node, $operations): void {
            $draft = $this->draft($node);
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                new DraftPatch($node, 'ru', $draft->version, 'b1', 'other-'.$node.'-'.$draft->version, $operations));
        });
    }

    public function test_independent_livewire_edit_requires_choice_and_confirmation_before_publish(): void
    {
        $revisions = $this->seedBaselineRevisions();
        $snapshot = $this->seedPickupPointsAndPrepareSnapshot(6);
        $this->asPublisherA(function () use ($revisions, $snapshot): void {
            $viewer = app(Viewer::class);
            $changes = new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revisions['delivery']],
                    'promo' => ['ru' => $revisions['promo']],
                    'weekly' => ['ru' => $revisions['weekly']],
                    'main-menu' => ['ru' => $revisions['menu']],
                ],
                snapshots: ['city' => $snapshot->toArray()],
            );
            $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer, $changes, 't35-public');
            self::assertSame(1, app(Publish::class)->handle($this->siteA, $viewer,
                PublishInput::fromCandidate($candidate, 't35-publish'))->generation);
        });
        $before = $this->dbSnapshot();
        $tab = $this->asEditorA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'delivery'])
            ->assertStatus(200)->call('setLocalField', 'intro-2', 'text', 'Second edit')->assertStatus(200));
        $this->win();
        $this->asEditorA(function () use ($tab): void {
            $tab->call('save')->assertStatus(200)->assertSet('status', 'stale')
                ->assertSee('Независимая правка')->assertSee('intro-2.text')->assertSee('Как найти пункт')
                ->assertSee('Second edit')->assertDontSee('Подтвердить область и выбор');
            self::assertCount(1, $tab->instance()->conflictDetails['fields']);
            $tab->call('chooseConflict', 0, 'mine')->assertStatus(200)->assertSee('Только на этой странице');
            self::assertSame(2, $this->draft()->version);
            $key = $tab->instance()->conflictDetails['plan']['key'];
            $tab->call('confirmConflict', $tab->instance()->conflictDetails['plan']['key'])->assertStatus(200)->assertSet('status', 'accepted');
            self::assertSame($key, $tab->instance()->lastReceipt->operationKey);
            self::assertSame(3, $this->draft()->version);
            $values = $this->draft()->body->slots['main']->placements[0]->overrides;
            self::assertSame('Winner', $values['heading']);
            self::assertSame('Second edit', $values['text']);
        });
        $after = $this->dbSnapshot();
        foreach (['pub_heads', 'pub_generations', 'pub_routes', 'cms_revisions', 'cms_references'] as $key) {
            self::assertSame($before[$key], $after[$key]);
        }
    }

    public function test_overlap_cancel_and_explicit_mixed_choices_after_reorder(): void
    {
        $this->seedBaselineRevisions();
        $tab = $this->tab();
        $this->write('delivery', [
            ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => 'Winner'],
            ['op' => 'reorder', 'slot' => 'main', 'order' => ['front-7', 'intro-2']],
        ]);
        $this->asEditorA(function () use ($tab): void {
            $before = $this->dbSnapshot();
            $tab->setLocalField('intro-2', 'heading', 'My version');
            $tab->setLocalField('intro-2', 'text', 'Independent');
            $tab->openImagePicker('intro-2', 'image');
            $editor = $tab->renderView();
            self::assertStringContainsString('data-editor-form', $editor);
            self::assertStringContainsString('data-media-library', $editor);
            $tab->save();
            self::assertSame(['intro-2', 'image'], $tab->imageTarget);
            $html = $tab->renderView();
            self::assertStringNotContainsString('data-editor-form', $html);
            self::assertStringNotContainsString('data-media-library', $html);
            foreach (['Конфликт поля', 'Выдача', 'Winner', 'My version', 'Независимая правка'] as $label) {
                self::assertStringContainsString($label, $html);
            }
            $cancel = clone $tab;
            $cancel->discardUnsaved();
            self::assertNull($cancel->conflictDetails);
            self::assertSame('Winner', $cancel->form->slots['main'][1]['fields']['heading']['value']);
            foreach ($tab->conflictDetails['fields'] as $index => $field) {
                if ($index === 1) {
                    try {
                        $tab->confirmConflict('unseen');
                        self::fail('Incomplete choices accepted');
                    } catch (ContentException $e) {
                        self::assertSame(409, $e->httpStatus);
                    }
                }
                $tab->chooseConflict($index, $field['overlap'] ? 'current' : 'mine');
            }
            self::assertSame($before, $this->dbSnapshot());
            $tab->confirmConflict($tab->conflictDetails['plan']['key']);
            $intro = $this->draft()->body->slots['main']->placements[1];
            self::assertSame('intro-2', $intro->instance);
            self::assertSame('Winner', $intro->overrides['heading']);
            self::assertSame('Independent', $intro->overrides['text']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_third_tab_and_changed_placements_require_fresh_section_impact(): void
    {
        $this->seedBaselineRevisions();
        $tab = $this->asEditorA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'weekly'])
            ->assertStatus(200)->call('setSectionField', 'limit', '9')->assertStatus(200));
        $this->write('weekly', [['op' => 'set_section_field', 'fieldId' => 'limit', 'value' => 7]]);
        $this->asEditorA(function () use ($tab): void {
            $tab->call('save')->assertStatus(200)->assertSee('Конфликт поля')
                ->call('chooseConflict', 0, 'mine')->assertStatus(200)->assertSee('promo-2')->assertSee('Без изменений');
        });
        $this->write('weekly', [['op' => 'set_section_field', 'fieldId' => 'limit', 'value' => 8]]);
        $this->asEditorA(function () use ($tab): void {
            $tab->call('confirmConflict', $tab->instance()->conflictDetails['plan']['key'])->assertStatus(200)->assertSee('подтвердите выбор заново')
                ->assertSet('conflictDetails.plan', null);
            self::assertSame(8, $this->draft('weekly')->body->values['limit']);
            self::assertSame(9, $tab->instance()->conflictDetails['fields'][0]['mine']);
            $tab->call('chooseConflict', 0, 'mine')->assertStatus(200);
            $this->assertCleanScopeTickets();
        });
        $this->write('delivery', [['op' => 'reset_field', 'instance' => 'front-7', 'fieldId' => 'limit']]);
        $this->asEditorA(function () use ($tab): void {
            $tab->call('confirmConflict', $tab->instance()->conflictDetails['plan']['key'])->assertStatus(200)->assertSet('conflictDetails.plan', null);
            self::assertSame(3, $this->draft('weekly')->version);
            $tab->call('chooseConflict', 0, 'mine')->assertStatus(200)->assertSee('Изменится')
                ->assertDontSee('Без изменений')->call('confirmConflict', $tab->instance()->conflictDetails['plan']['key'])->assertStatus(200);
            self::assertSame(9, $this->draft('weekly')->body->values['limit']);
            self::assertSame(4, $this->draft('weekly')->version);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_shared_text_changes_only_placements_whose_block_declares_text(): void
    {
        $this->seedDraft('shared', new SectionBody(['heading' => 'Title', 'text' => 'Original']));
        $this->seedDraft('article', new PageBody(null, 'article', [], [
            'main' => new Slot('main', [new Placement('body', 'core.text-media', 1, preset: 'shared')]),
        ]));
        $this->seedDraft('cover', new PageBody(null, 'cover', [], [
            'main' => new Slot('main', [new Placement('title', 'core.heading', 1, preset: 'shared')]),
        ]));
        $tab = $this->asEditorA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'shared'])
            ->assertStatus(200)->call('setSectionField', 'text', 'My text')->assertStatus(200));
        $this->write('shared', [['op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Winner']]);
        $this->asEditorA(function () use ($tab): void {
            $tab->call('save')->assertStatus(200)->assertSee('Независимая правка')
                ->call('chooseConflict', 0, 'mine')->assertStatus(200)
                ->assertSee('article · body · Изменится')->assertSee('cover · title · Без изменений')
                ->assertSee('Связано страниц — 2, изменится — 1.');
            $plan = $tab->instance()->conflictDetails['plan'];
            self::assertSame(['article' => true, 'cover' => false], array_column($plan['impact'][0]['placements'], 'changed', 'nodeId'));
            self::assertSame(2, $this->draft('shared')->version);
            $tab->call('confirmConflict', $plan['key'])->assertStatus(200)->assertSet('status', 'accepted');
            $saved = $this->draft('shared');
            self::assertSame(3, $saved->version);
            self::assertSame('Winner', $saved->body->values['heading']);
            self::assertSame('My text', $saved->body->values['text']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_sealed_dependent_draft_change_invalidates_shared_confirmation(): void
    {
        $this->seedDraft('shared', new SectionBody(['heading' => 'Title']));
        $this->seedDraft('inherited', new SectionBody(['preset' => 'shared']));
        $sealed = $this->asPublisherA(fn () => app(SealRevision::class)->handle(
            $this->siteA, app(Viewer::class), new SealRequest('inherited', 'ru', 1)));
        $this->seedDraft('downstream', new PageBody(null, 'downstream', [], [
            'main' => new Slot('main', [new Placement('title', 'core.heading', 1, preset: 'inherited')]),
        ]));
        $tab = $this->tab('shared');
        $this->write('shared', [['op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Winner']]);
        $plan = $this->asEditorA(function () use ($tab): array {
            $tab->setSectionField('heading', 'Mine');
            $tab->save();
            self::assertTrue($tab->conflictDetails['fields'][0]['overlap']);
            $tab->chooseConflict(0, 'mine');
            $plan = $tab->conflictDetails['plan'];
            self::assertSame(['downstream' => true], array_column($plan['impact'][0]['placements'], 'changed', 'nodeId'));

            return $plan;
        });
        $this->write('inherited', [['op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Child']]);
        $this->asEditorA(function () use ($tab, $plan, $sealed): void {
            self::assertSame(2, $this->draft('inherited')->version);
            self::assertSame($sealed->revision, app(DocumentRows::class)->latestRevisionNumber($this->siteA, $this->draft('inherited')->key));
            $before = $this->dbSnapshot();
            $tab->confirmConflict($plan['key']);
            self::assertSame('impact_changed', $tab->conflictDetails['code']);
            self::assertSame([], $tab->conflictDetails['choices']);
            self::assertNull($tab->conflictDetails['plan']);
            self::assertSame('Mine', $tab->conflictDetails['fields'][0]['mine']);
            self::assertSame('Winner', $this->draft('shared')->body->values['heading']);
            self::assertSame($before, $this->dbSnapshot());
            $tab->chooseConflict(0, 'mine');
            $fresh = $tab->conflictDetails['plan'];
            self::assertNotSame($plan['key'], $fresh['key']);
            self::assertSame($plan['impact'][0]['placements'], $fresh['impact'][0]['placements']);
            self::assertNotSame($plan['impact'][0]['digest'], $fresh['impact'][0]['digest']);
            $tab->confirmConflict($fresh['key']);
            self::assertSame(3, $this->draft('shared')->version);
            self::assertSame('Mine', $this->draft('shared')->body->values['heading']);
            self::assertSame('Child', $this->draft('inherited')->body->values['heading']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_exact_replay_of_new_local_override_hashes_stored_document(): void
    {
        $this->seedBaselineRevisions();
        $tab = $this->tab('promo');
        $this->write('promo', [['op' => 'set_variant', 'instance' => 'promo-2', 'variant' => 'default']]);
        $this->asEditorA(function () use ($tab): void {
            self::assertArrayNotHasKey('limit', $this->draft('promo')->body->slots['main']->placements[0]->overrides);
            $tab->setLocalField('promo-2', 'limit', 9);
            $tab->save();
            $tab->chooseConflict(0, 'mine');
            $key = $tab->conflictDetails['plan']['key'];
            $retry = clone $tab;
            $tab->confirmConflict($key);
            $saved = $this->draft('promo');
            self::assertSame(3, $saved->version);
            $placement = $saved->body->slots['main']->placements[0];
            self::assertSame('default', $placement->variant);
            self::assertSame('city', $placement->overrides['collection']);
            self::assertSame(9, $placement->overrides['limit']);
            self::assertFalse($tab->lastReceipt->replayed);
            self::assertSame($saved->canonicalHash(), $tab->lastReceipt->documentHash);
            $before = $this->dbSnapshot();
            $retry->confirmConflict($key);
            self::assertSame(array_replace($tab->lastReceipt->toLivewire(), ['replayed' => true]), $retry->lastReceipt->toLivewire());
            self::assertSame(3, $this->draft('promo')->version);
            self::assertSame($before, $this->dbSnapshot());
        });
    }

    public function test_sealed_preset_active_draft_invalidates_local_reset(): void
    {
        $this->seedBaselineRevisions();
        $tab = $this->tab();
        $this->win();
        $this->asEditorA(function () use ($tab): void {
            $tab->resetField('front-7', 'limit');
            $tab->save();
            $tab->chooseConflict(0, 'mine');
        });
        $this->write('weekly', [['op' => 'set_section_field', 'fieldId' => 'limit', 'value' => 10]]);
        $this->asEditorA(function () use ($tab): void {
            $tab->confirmConflict($tab->conflictDetails['plan']['key']);
            self::assertSame('impact_changed', $tab->conflictDetails['code']);
            self::assertNull($tab->conflictDetails['plan']);
            self::assertSame(4, $this->draft()->body->slots['main']->placements[1]->overrides['limit']);
            $tab->chooseConflict(0, 'mine');
            $tab->confirmConflict($tab->conflictDetails['plan']['key']);
            self::assertArrayNotHasKey('limit', $this->draft()->body->slots['main']->placements[1]->overrides);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_real_rollback_and_exact_retry_return_original_receipt(): void
    {
        $this->seedBaselineRevisions();
        $tab = $this->tab();
        $this->win();
        $this->asEditorA(function () use ($tab): void {
            $tab->setLocalField('intro-2', 'heading', 'My version');
            $tab->save();
            $tab->chooseConflict(0, 'mine');
            $retry = clone $tab;
            $where = (new DocumentKey($this->siteA, 'delivery', 'ru'))->columns();
            $before = $this->readInFreshConnection('cms_drafts', $where)['rows'];
            $armed = true;
            DB::listen(function (QueryExecuted $event) use (&$armed): void {
                if ($armed && str_contains(strtolower($event->sql), 'update cms_drafts')) {
                    $armed = false;
                    self::assertTrue($event->connection->getPdo()->inTransaction());
                    throw new \RuntimeException('t35-after-write');
                }
            });
            try {
                $tab->confirmConflict($tab->conflictDetails['plan']['key']);
                self::fail('Expected interrupted UPDATE');
            } catch (\RuntimeException $e) {
                self::assertSame('t35-after-write', $e->getMessage());
            }
            self::assertFalse($armed);
            self::assertSame($before, $this->readInFreshConnection('cms_drafts', $where)['rows']);
            self::assertContains('rolled-back', $this->assertCleanScopeTickets());
            $tab->confirmConflict($tab->conflictDetails['plan']['key']);
            self::assertFalse($tab->lastReceipt->replayed);
            $retry->confirmConflict($retry->conflictDetails['plan']['key']);
            self::assertSame(array_replace($tab->lastReceipt->toArray(), ['replayed' => true]), $retry->lastReceipt->toArray());
            self::assertSame(3, $this->draft()->version);
            self::assertSame('My version', $this->draft()->body->slots['main']->placements[0]->overrides['heading']);
            $this->assertCleanScopeTickets();
        });
    }

    public function test_locked_browser_state_cannot_inject_operations_or_versions(): void
    {
        $this->seedBaselineRevisions();
        $tab = $this->asEditorA(fn () => Livewire::test(EditPage::class, ['nodeId' => 'delivery'])->assertStatus(200));
        $this->win();
        $this->asEditorA(function () use ($tab): void {
            $before = $this->dbSnapshot();
            try {
                $tab->set('form.expectedVersion', 2);
                self::fail('Unlocked form');
            } catch (CannotUpdateLockedPropertyException) {
                self::assertSame(2, $this->draft()->version);
            }
            $tab->call('setLocalField', 'intro-2', 'heading', 'Local')->assertStatus(200)->call('save')->assertStatus(200);
            try {
                $tab->set('conflictDetails.fields.0.op.value', 'Injected');
                self::fail('Unlocked intent');
            } catch (CannotUpdateLockedPropertyException) {
                self::assertSame($before, $this->dbSnapshot());
            }
        });
    }

    public function test_stale_menu_resume_returns409_without_field_comparison(): void
    {
        $revision = $this->seedBaselineRevisions()['menu'];
        $this->asPublisherA(function (): void {
            $draft = $this->draft('main-menu');
            app(SaveDraft::class)->discardDraft($this->siteA, app(Viewer::class), $draft->key, $draft->version);
        });
        [$initial, $send] = $this->openHttpEditor('main-menu');
        $response = $send($initial, [['path' => '', 'method' => 'selectMenuRevision', 'params' => [$revision]]])
            ->assertStatus(200);
        self::assertStringContainsString('Меню сайта', $response->json('components.0.effects.html'));
        $selected = $response->json('components.0.snapshot');
        self::assertSame('', json_decode($selected, true, flags: JSON_THROW_ON_ERROR)['data']['draftBase']);
        $save = ['path' => '', 'method' => 'save', 'params' => []];
        $edit = ['path' => '', 'method' => 'setMenuItem', 'params' => [0, 'label', 'Winner-menu']];
        $send($selected, [$edit, $save])->assertStatus(200)->assertSee('Winner-menu');
        $before = $this->dbSnapshot();
        $edit['params'][2] = 'Stale-menu';
        $send($selected, [$edit, $save])->assertStatus(409)->assertJsonPath('code', 'stale_draft')
            ->assertDontSee('Stale-menu')->assertDontSee('Winner-menu');
        self::assertSame($before, $this->dbSnapshot());
        $this->assertCleanScopeTickets();
    }

    public function test_parent_removal_requires_explicit_choice_alongside_winning_edit(): void
    {
        $this->seedBaselineRevisions();
        $this->write('delivery', [['op' => 'set_page_metadata', 'parentId' => 'promo']]);
        $tab = $this->tab();
        $this->win();
        $this->asEditorA(function () use ($tab): void {
            $tab->setPageMetadata('parentId', '');
            $tab->save();
            self::assertCount(1, $tab->conflictDetails['fields']);
            $field = $tab->conflictDetails['fields'][0];
            self::assertSame('parentId', $field['fieldId']);
            self::assertSame('promo', $field['base']['value']);
            self::assertFalse($field['overlap']);
            self::assertNull($field['mine']);
            $tab->chooseConflict(0, 'mine');
            $plan = $tab->conflictDetails['plan'];
            self::assertStringContainsString('delivery.parentId', $plan['impact'][0]['summary']);
            self::assertSame('promo', $this->draft()->body->parentId);
            $tab->confirmConflict($plan['key']);
            self::assertNull($this->draft()->body->parentId);
            self::assertSame('Winner', $this->draft()->body->slots['main']->placements[0]->overrides['heading']);
            $this->assertCleanScopeTickets();
        });
    }

    private function openHttpEditor(string $node): array
    {
        auth()->guard()->setUser($this->editorA);
        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $html = $this->get('https://a.test/admin/content/editor/'.$node)->assertStatus(200)->getContent();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $url = $dom->querySelector('script[data-update-uri]')->getAttribute('data-update-uri');
        $initial = $dom->querySelector('section.cms-editor')->getAttribute('wire:snapshot');
        $send = function (string $snapshot, array $calls) use ($url): TestResponse {
            auth()->guard()->setUser($this->editorA);
            $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);

            return $this->postJson($url, ['components' => [[
                'snapshot' => $snapshot, 'updates' => [], 'calls' => $calls,
            ]]], ['X-Livewire' => 'true']);
        };

        return [$initial, $send];
    }

    public function test_http_stale_control_deleted_placement_and_revocation_never_reissue_values(): void
    {
        $this->seedBaselineRevisions();
        [$initial, $send] = $this->openHttpEditor('delivery');
        $this->win('Winner-private');
        $edit = ['path' => '', 'method' => 'setLocalField', 'params' => ['intro-2', 'heading', 'Mine-private']];
        $save = ['path' => '', 'method' => 'save', 'params' => []];
        $send($initial, [$edit, array_replace($save, ['params' => ['control']])])
            ->assertStatus(409)->assertJsonPath('code', 'stale_draft')->assertDontSee('Mine-private');
        $this->assertCleanScopeTickets();
        $stale = $send($initial, [$edit, $save])->assertStatus(200)->assertSee('Mine-private');
        $choose = ['path' => '', 'method' => 'chooseConflict', 'params' => [0, 'mine']];
        $confirm = ['path' => '', 'method' => 'confirmConflict', 'params' => ['unseen']];
        $send($stale->json('components.0.snapshot'), [$choose, $confirm])->assertStatus(409)
            ->assertJsonPath('code', 'confirmation_required');
        $response = $send($stale->json('components.0.snapshot'), [$choose])->assertStatus(200);
        $ready = $response->json('components.0.snapshot');
        self::assertSame(1, preg_match('/resolve-[a-f0-9]{32}/', $response->json('components.0.effects.html'), $match));
        $confirm['params'] = [$match[0]];
        $this->write('delivery', [['op' => 'delete', 'slot' => 'main', 'instance' => 'intro-2']]);
        $before = $this->dbSnapshot();
        $send($ready, [$confirm])->assertStatus(409)->assertJsonPath('code', 'field_unavailable')
            ->assertDontSee('Mine-private')->assertDontSee('Winner-private');
        self::assertSame($before, $this->dbSnapshot());
        $this->asAdminA(fn () => app(RoleAdministration::class)->unassign($this->editorRoleId, $this->editorA));
        $send($ready, [['path' => '', 'method' => 'chooseConflict', 'params' => [-1, 'invalid']]])
            ->assertStatus(403)->assertDontSee('Mine-private')->assertDontSee('Winner-private');
        $send($ready, [$confirm])->assertStatus(403)->assertDontSee('Mine-private')->assertDontSee('Winner-private');
        $this->assertCleanScopeTickets();
    }
}
