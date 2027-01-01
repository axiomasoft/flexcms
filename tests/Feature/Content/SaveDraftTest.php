<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\CreatePage;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\Editing\PageMetadataController;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\Models\StaffUser;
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

    public function test_navigation_reads_one_locale_in_constant_queries_and_rechecks_grants(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->createStaff();
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $site = AssignmentScopeRef::of('site', $this->siteId);
        foreach (['panel', 'write', 'preview', 'read'] as $action) {
            $grants->grantPermission('cms.document.'.$action, on: $site);
        }
        $this->actingAs($staff, StaffUser::AUTH_GUARD);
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
        self::assertGreaterThan(0, $one);
        self::assertSame($one, $this->captureQueryCount($targets));

        $grants->revokePermission('cms.document.preview', on: $site);
        self::assertSame([], $targets());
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
    }
}
