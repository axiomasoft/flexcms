<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\CreateMenu;
use Flex\Content\CreatePage;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\Editing\PageMetadataController;
use Flex\Content\Editing\SharedSections;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\PageWorkspace;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\Models\StaffUser;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\AssertsQueryBudget;
use Tests\Support\CompilesCmsBlocks;

final class SaveDraftTest extends AssembledAppTestCase
{
    use AssertsQueryBudget;
    use CompilesCmsBlocks;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(0, Artisan::call('migrate', ['--path' => 'packages/content/database/migrations/tenant', '--force' => true]), Artisan::output());
        $this->enterSite($this->siteId);
        $directory = sys_get_temp_dir().'/draft-'.bin2hex(random_bytes(8));
        try {
            $this->compileCmsBlocks($directory);
        } finally {
            (new Filesystem)->deleteDirectory($directory);
        }
    }

    private function navigationEditor(): StaffUser
    {
        $staff = $this->createStaff();
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $site = AssignmentScopeRef::of('site', $this->siteId);
        foreach (['panel', 'write', 'preview', 'read'] as $action) {
            $grants->grantPermission('cms.document.'.$action, on: $site);
        }
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        return $staff;
    }

    public function test_draft_lookup_reads_owner_and_locale_together_even_when_no_draft_is_visible(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->navigationEditor();
        $node = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => 'create', 'slug' => 'guide', 'title' => 'Guide',
        ]);
        $rows = $this->app->make(DocumentRows::class);
        $id = $rows->requireDocumentId($scope, $node);
        $key = new DocumentKey($scope, $node, 'ru');
        $read = static fn () => $rows->readDraftTarget($scope, $key);
        self::assertSame(1, $this->captureQueryCount($read));
        $target = $read();
        self::assertNotNull($target);
        self::assertSame($id, $target['documentId']);
        self::assertSame(1, $target['draft']?->version);
        $empty = ['documentId' => $id, 'kind' => NodeKind::Page, 'draft' => null];
        self::assertSame($empty, $rows->readDraftTarget($scope, new DocumentKey($scope, $node, 'en')));
        self::assertNull($rows->readDraftTarget($scope, new DocumentKey($scope, 'missing', 'ru')));
        $this->app->make(SaveDraft::class)->discardDraft($scope, $staff, $key, 1, 'drop');
        self::assertSame($empty, $read());
    }

    public function test_section_list_reads_each_version_once_and_skips_only_missing_translations(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->navigationEditor();
        $sections = $this->app->make(SharedSections::class);
        $documents = new DocumentManager(DB::connection());
        $save = $this->app->make(SaveDraft::class);
        foreach (['draft', 'sealed'] as $handle) {
            $documents->create($scope, new NewDocument(handle: $handle, kind: NodeKind::Section, locale: 'ru', slug: $handle, title: $handle));
            $draft = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($scope, $handle, 'ru'), 0, null,
                new SectionBody(['heading' => 'First', 'text' => 'Body']));
            $save->handle($scope, $staff, new DraftPatch($handle, 'ru', 0, 'r1', $handle, []), $draft);
        }
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest('sealed', 'ru', 1));
        $save->handle($scope, $staff, new DraftPatch('sealed', 'ru', 1, 'r1', 'update', [[
            'op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Second',
        ]]));
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (preg_match('/\bcms_(documents|drafts|revisions)\b/i', $query->sql) === 1) {
                $reads++;
            }
        });
        $all = $sections->all($scope, $staff, 'ru');
        self::assertSame(['d1', 'w1'], array_column($all, 'version'));
        self::assertSame('First', $all['sealed']['values']['heading']);
        self::assertLessThanOrEqual(8, $reads);
        $locked = DB::transaction(static fn (): array => $sections->require($scope, $staff, 'ru', 'sealed', forWrite: true, activeDrafts: true));
        self::assertSame('Second', $locked['sealed']['values']['heading']);
        self::assertSame([], $sections->all($scope, $staff, 'en'));
        try {
            $sections->require($scope, $staff, 'en', 'sealed');
            self::fail('A required section cannot be skipped');
        } catch (ContentException $error) {
            self::assertSame('unknown_section', $error->errorCode);
        }

        $this->app->make(AzGuard::class)->panel('admin')->for($staff)
            ->revokePermission('cms.document.read', on: AssignmentScopeRef::of('site', $this->siteId));
        $reads = 0;
        try {
            $sections->all($scope, $staff, 'ru');
            self::fail('Section list remained accessible after revocation');
        } catch (ContentException $error) {
            self::assertSame('forbidden', $error->errorCode);
            self::assertSame(0, $reads);
        }
    }

    public function test_cancelling_a_resumed_menu_returns_to_revision_selection_without_creating_a_draft(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->navigationEditor();
        $menu = $this->app->make(CreateMenu::class)->handle($scope, $staff, 'ru');
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($menu, 'ru', 1));
        $key = new DocumentKey($scope, $menu, 'ru');
        $this->app->make(SaveDraft::class)->discardDraft($scope, $staff, $key, 1, 'drop');
        $this->app->make(ContextStateHolder::class)->setPrincipal($staff);
        $editor = new EditPage;
        $editor->mount($menu);
        $editor->selectMenuRevision(1);
        $editor->addMenuItem();
        self::assertTrue($editor->hasUnsavedChanges);

        $editor->discardUnsaved();

        self::assertNull($editor->form);
        self::assertNull($editor->resumeRevision);
        self::assertFalse($editor->hasUnsavedChanges);
        self::assertNull($this->app->make(DocumentRepository::class)->readDraft($scope, $key));
        $editor->selectMenuRevision(1);
        self::assertSame([], $editor->form?->menuItems);
    }

    public function test_navigation_reads_one_locale_in_constant_queries_and_rechecks_grants(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->navigationEditor();
        $metadata = $this->app->make(PageMetadataController::class);
        $targets = static fn (): array => $metadata->navigationTargets($scope, $staff, 'ru');
        $create = $this->app->make(CreatePage::class);
        $save = $this->app->make(SaveDraft::class);
        $seal = $this->app->make(SealRevision::class);
        $expected = [];
        $one = 0;
        for ($i = 1; $i <= 8; $i++) {
            $node = $create->handle($scope, $staff, static fn (): array => [
                'operationKey' => 'create-'.$i, 'slug' => 'page-'.$i, 'title' => 'Page '.$i,
            ]);
            $expected[$node] = 'Page '.$i;
            if ($i % 2 === 0) {
                $seal->handle($scope, $staff, new SealRequest($node, 'ru', 1));
                $save->discardDraft($scope, $staff, new DocumentKey($scope, $node, 'ru'), 1, 'drop-'.$i);
            }
            if ($i === 1) {
                self::assertCount(1, $targets());
                $one = $this->captureQueryCount($targets);
            }
        }
        ksort($expected);
        self::assertSame($expected, array_column($targets(), 'title', 'nodeId'));
        self::assertSame([], $metadata->navigationTargets($scope, $staff, 'en'));
        $pageQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$pageQueries): void {
            if (preg_match('/\bcms_(documents|document_variants|drafts|revisions)\b/i', $query->sql) === 1) {
                $pageQueries[] = $query->sql;
            }
        });
        self::assertGreaterThan(0, $one);
        self::assertSame($one, $this->captureQueryCount($targets));
        self::assertCount(1, $pageQueries);

        $this->app->make(AzGuard::class)->panel('admin')->for($staff)
            ->revokePermission('cms.document.preview', on: AssignmentScopeRef::of('site', $this->siteId));
        $pageQueries = [];
        self::assertSame([], $targets());
        self::assertSame([], $pageQueries);
    }

    public function test_navigation_prefers_the_draft_then_verifies_the_latest_revision_after_discard(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->navigationEditor();
        $workspace = $this->app->make(PageWorkspace::class);
        $targets = static fn (): array => $workspace->navigationTargets($scope, $staff, 'ru');
        $node = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => 'create', 'slug' => 'guide', 'title' => 'First revision',
        ]);
        $seal = $this->app->make(SealRevision::class);
        $save = $this->app->make(SaveDraft::class);
        $seal->handle($scope, $staff, new SealRequest($node, 'ru', 1));
        $save->handle($scope, $staff, new DraftPatch($node, 'ru', 1, 'r1', 'rename', [[
            'op' => 'set_page_metadata', 'seo' => ['title' => 'Second revision'],
        ]]));
        $seal->handle($scope, $staff, new SealRequest($node, 'ru', 2));
        $save->handle($scope, $staff, new DraftPatch($node, 'ru', 2, 'r1', 'edit', [[
            'op' => 'set_page_metadata', 'seo' => ['title' => 'Unsealed draft'],
        ]]));

        self::assertSame([['nodeId' => $node, 'title' => 'Unsealed draft']], $targets());
        $save->discardDraft($scope, $staff, new DocumentKey($scope, $node, 'ru'), 3, 'discard');
        self::assertSame([['nodeId' => $node, 'title' => 'Second revision']], $targets());

        self::assertSame(1, DB::table('cms_revisions')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $this->siteId)
            ->where('locale', 'ru')
            ->where('revision', 2)
            ->update(['document_hash' => str_repeat('0', 64)]));
        try {
            $targets();
            self::fail('Navigation accepted a corrupt revision');
        } catch (ContentException $e) {
            self::assertSame('corrupt_revision', $e->errorCode);
            self::assertSame(500, $e->httpStatus);
        }
    }

    public function test_locked_draft_distinguishes_retry_no_op_stale_edit_and_recreation(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->createStaff();
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $site = AssignmentScopeRef::of('site', $this->siteId);
        $grants->grantPermission('cms.document.write', on: $site);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        $node = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => 'create', 'slug' => 'guide', 'title' => 'Guide', 'index' => true,
        ]);
        $save = $this->app->make(SaveDraft::class);
        $patch = new DraftPatch($node, 'ru', 1, 'r1', 'edit', [[
            'op' => 'add', 'slot' => 'main', 'instance' => 'welcome', 'type' => 'core.text-media',
            'variant' => 'default', 'overrides' => ['heading' => 'Guide', 'text' => 'One'],
        ]]);
        $receipt = $save->handle($scope, $staff, $patch);
        self::assertSame(2, $receipt->version);
        self::assertFalse($receipt->replayed);
        $noOp = $save->handle($scope, $staff, new DraftPatch($node, 'ru', 2, 'r1', 'empty', []));
        self::assertSame($receipt->toArray(), $noOp->toArray());
        $retry = $save->handle($scope, $staff, $patch);
        self::assertSame(array_replace($receipt->toArray(), ['replayed' => true]), $retry->toArray());

        foreach (['edit' => 'idempotency_conflict', 'other' => 'stale_draft'] as $key => $error) {
            try {
                $save->handle($scope, $staff, new DraftPatch($node, 'ru', 1, 'r1', $key, []));
                self::fail('Conflicting patch accepted');
            } catch (ContentException $e) {
                self::assertSame($error, $e->errorCode);
            }
        }

        $document = new DocumentKey($scope, $node, 'ru');
        $documents = $this->app->make(DocumentRepository::class);
        $stored = $documents->readDraft($scope, $document);
        self::assertNotNull($stored);
        self::assertSame($stored->canonicalHash(), $receipt->documentHash);
        self::assertSame(3, $save->discardDraft($scope, $staff, $document, 2, 'discard'));
        try {
            $save->handle($scope, $staff, $patch);
            self::fail('A discarded draft must not be replayed');
        } catch (ContentException $e) {
            self::assertSame('stale_draft', $e->errorCode);
        }

        $initial = $stored->withBody($stored->body, 0);
        $recreated = $save->handle($scope, $staff, new DraftPatch($node, 'ru', 0, 'r1', 'recreate', []), $initial);
        self::assertSame(4, $recreated->version);

        // Commit revocation between admission and the start of the write transaction.
        $revoke = true;
        DB::connection()->beforeStartingTransaction(static function () use (&$revoke, $grants, $site): void {
            if ($revoke) {
                $revoke = false;
                $grants->revokePermission('cms.document.write', on: $site);
            }
        });
        try {
            $save->handle($scope, $staff, $patch);
            self::fail('Authorization must be rechecked before version checks');
        } catch (ContentException $e) {
            self::assertSame('forbidden', $e->errorCode);
        }
        self::assertFalse($revoke);
        self::assertSame(0, DB::transactionLevel());
        self::assertSame(4, DB::table('cms_drafts')->value('version'));

        // After seal + discard (no draft row content, no initialDocument), SaveDraft resumes from latest sealed revision.
        $grants->grantPermission('cms.document.write', on: $site);
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($node, 'ru', 4));
        $save->discardDraft($scope, $staff, $document, 4, 'discard-before-resume');
        $resumedPatch = new DraftPatch($node, 'ru', 0, 'r1', 'resume-from-sealed', [[
            'op' => 'set_page_metadata', 'seo' => ['title' => 'Resumed'],
        ]]);
        $resumed = $save->handle($scope, $staff, $resumedPatch);
        self::assertSame(6, $resumed->version);
        self::assertFalse($resumed->replayed);
        $replayed = $save->handle($scope, $staff, $resumedPatch);
        self::assertTrue($replayed->replayed);
        self::assertSame(6, $replayed->version);

        // Stale baseRevision after discard must fail with stale_draft 409 instead of overwriting newer revision.
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($node, 'ru', 6));
        $save->discardDraft($scope, $staff, $document, 6, 'discard-stale-base');
        try {
            $save->handle($scope, $staff, new DraftPatch($node, 'ru', 0, 'r1', 'stale-base-op', [[
                'op' => 'set_page_metadata', 'seo' => ['title' => 'Stale'],
            ]], baseRevision: 1));
            self::fail('Expected stale_draft for mismatched baseRevision.');
        } catch (ContentException $e) {
            self::assertSame('stale_draft', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
    }

    public function test_saving_section_draft_locks_all_sections_in_constant_sql_count(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->navigationEditor();
        $documents = new DocumentManager(DB::connection());
        $save = $this->app->make(SaveDraft::class);
        $seal = $this->app->make(SealRevision::class);

        $seedSection = static function (string $handle) use ($documents, $scope, $save, $staff, $seal): void {
            $documents->create($scope, new NewDocument($handle, NodeKind::Section, 'ru', $handle, $handle));
            $draft = new DraftDocument(
                1,
                1,
                NodeKind::Section,
                new DocumentKey($scope, $handle, 'ru'),
                0,
                null,
                new SectionBody(['heading' => 'H '.$handle, 'text' => 'Body']),
            );
            $save->handle($scope, $staff, new DraftPatch($handle, 'ru', 0, 'r1', 'seed-'.$handle, []), $draft);
            $seal->handle($scope, $staff, new SealRequest($handle, 'ru', 1));
        };

        for ($i = 0; $i < 10; $i++) {
            $seedSection(sprintf('sec-%02d', $i));
        }

        $sql10 = $this->captureQueryCount(static fn () => $save->handle(
            $scope,
            $staff,
            new DraftPatch('sec-00', 'ru', 1, 'r1', 'update-10', [[
                'op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Updated 10',
            ]]),
        ));

        for ($i = 10; $i < 50; $i++) {
            $seedSection(sprintf('sec-%02d', $i));
        }

        $sectionLockQueries = 0;
        DB::listen(static function (QueryExecuted $query) use (&$sectionLockQueries): void {
            if (str_contains($query->sql, 'cms_documents') && preg_match('/\bfor update$/i', trim($query->sql)) === 1) {
                $sectionLockQueries++;
            }
        });

        $sql50 = $this->captureQueryCount(static fn () => $save->handle(
            $scope,
            $staff,
            new DraftPatch('sec-00', 'ru', 2, 'r1', 'update-50', [[
                'op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Updated 50',
            ]]),
        ));

        self::assertSame($sql10, $sql50);
        self::assertSame(2, $sectionLockQueries);

        // Reciprocal section link must still be rejected as a cycle.
        $save->handle($scope, $staff, new DraftPatch('sec-01', 'ru', 1, 'r1', 'link-01-00', [[
            'op' => 'set_section_field', 'fieldId' => 'preset', 'value' => 'sec-00',
        ]]));
        try {
            $save->handle($scope, $staff, new DraftPatch('sec-00', 'ru', 3, 'r1', 'cycle-00-01', [[
                'op' => 'set_section_field', 'fieldId' => 'preset', 'value' => 'sec-01',
            ]]));
            self::fail('Expected section_cycle exception.');
        } catch (ContentException $e) {
            self::assertSame('section_cycle', $e->errorCode);
        }
    }
}
