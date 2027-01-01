<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\SaveDraft;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Seo\Operations\UpdateSeoMetaOperation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\AssembledAppTestCase;
use TypeError;

/**
 * R-19 assembled PG17 verification (zero container doubles):
 * - Calling SaveDraft::saveDocument(), SealRevision::sealDocument(), and UpdateSeoMetaOperation::handle()
 *   without a Principal throws TypeError.
 * - Real AzGuard denies unprivileged staff and ungranted Principal::system() while allowing granted owner.
 */
final class AssembledAuthorizationEnforcementTest extends AssembledAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        foreach ([
            $root.'/core/foundation/database/migrations/tenant',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/seo/database/migrations',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }
        $this->enterSite($this->siteId);
    }

    public function test_missing_principal_throws_type_error_and_real_azguard_enforces_denials(): void
    {
        $owner = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $unprivileged = $this->createStaff();
        $system = AccessPrincipal::system('bundle-import', $this->installationId);

        $ctx = $this->app->make(ExecutionContext::class);
        $docId = (string) Str::uuid7();
        (new DocumentManager(DB::connection()))->create($ctx, 'auth-test', NodeKind::Page, 'ru', 'auth-test', 'Auth Test', documentId: $docId);

        $saveDraft = SaveDraft::forConnection(DB::connection(), $this->app->make(AccessChecker::class));
        $sealRevision = SealRevision::forConnection(DB::connection(), $this->app->make(AccessChecker::class));
        $updateSeo = $this->app->make(UpdateSeoMetaOperation::class);

        $patch = new DocumentDraftPatch($docId, 'ru', 0, 'r19-op-1', [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'auth-test',
            'seo' => ['title' => 'T', 'index' => true],
            'slots' => ['main' => []],
        ]);
        $revReq = new RevisionRequest($docId, 'ru', 1, 'draft');

        // 1. Omitting Principal raises TypeError immediately (ArgumentCountError extends TypeError).
        foreach ([
            [$saveDraft, 'saveDocument', [$ctx, $patch]],
            [$sealRevision, 'sealDocument', [$ctx, $revReq]],
            [$updateSeo, 'handle', [$ctx, 'store.product', $docId, 'ru', ['metaTitle' => 'X'], 0]],
        ] as [$target, $method, $args]) {
            try {
                (new \ReflectionMethod($target, $method))->invokeArgs($target, $args);
                self::fail("Expected TypeError when Principal is omitted on {$method}.");
            } catch (TypeError) {
                self::addToAssertionCount(1);
            }
        }

        // 2. Unprivileged staff & ungranted Principal::system() are denied by real AzGuard.
        foreach ([$unprivileged, $system] as $deniedPrincipal) {
            try {
                $saveDraft->saveDocument($ctx, $patch, $deniedPrincipal);
                self::fail('Expected 403 ContentException from SaveDraft::saveDocument().');
            } catch (ContentException $e) {
                self::assertSame(403, $e->httpStatus);
            }

            try {
                $sealRevision->sealDocument($ctx, $revReq, $deniedPrincipal);
                self::fail('Expected 403 ContentException from SealRevision::sealDocument().');
            } catch (ContentException $e) {
                self::assertSame(403, $e->httpStatus);
            }

            try {
                $this->app->make(ContentAuthorizer::class)->assertAllowed($ctx, $deniedPrincipal, 'write');
                self::fail('Expected 403 ContentException from ContentAuthorizer.');
            } catch (ContentException $e) {
                self::assertSame(403, $e->httpStatus);
            }

            try {
                $this->app->make(PublicationAuthorizer::class)->assertAllowed($ctx, $deniedPrincipal, 'publish');
                self::fail('Expected 403 PublicationException from PublicationAuthorizer.');
            } catch (PublicationException $e) {
                self::assertSame(403, $e->httpStatus);
            }

            try {
                $updateSeo->handle($ctx, 'store.product', $docId, 'ru', ['metaTitle' => 'X'], 0, $deniedPrincipal);
                self::fail('Expected 403 RuntimeException from UpdateSeoMetaOperation.');
            } catch (RuntimeException $e) {
                self::assertSame(403, $e->getCode());
            }
        }

        // 3. Real granted site owner succeeds across SaveDraft, SealRevision, and UpdateSeoMetaOperation.
        $saved = $saveDraft->saveDocument($ctx, $patch, $owner);
        self::assertSame(1, $saved->version);

        $sealed = $sealRevision->sealDocument($ctx, $revReq, $owner);
        self::assertSame(1, $sealed['revision']);

        $seo = $updateSeo->handle($ctx, 'store.product', $docId, 'ru', ['metaTitle' => 'Allowed SEO'], 0, $owner);
        self::assertSame(1, $seo['version']);
    }
}
