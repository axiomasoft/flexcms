<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Editing\PageSeoPatch;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\ImportRevision;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\SavePageSeo;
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
use Tests\Support\SeedDocuments;
use TypeError;

/**
 * R-19 assembled PG17 verification (zero container doubles):
 * - Calling SavePageSeo::handle(), ImportRevision::handle(), and UpdateSeoMetaOperation::handle()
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
        (new DocumentManager(DB::connection()))->create($ctx, new NewDocument(handle: 'auth-test', kind: NodeKind::Page, locale: 'ru', slug: 'auth-test', title: 'Auth Test', documentId: $docId));

        (new SeedDocuments(DB::connection(), $owner->id))->draft($ctx, $docId, ['slug' => 'auth-test', 'seo' => ['title' => 'T', 'index' => true]]);
        $savePageSeo = $this->app->make(SavePageSeo::class);
        $importRevision = $this->app->make(ImportRevision::class);
        $updateSeo = $this->app->make(UpdateSeoMetaOperation::class);

        $patch = new PageSeoPatch($docId, $docId, 'ru', 1, 'r19-op-1', ['title' => 'Changed']);
        $envelope = ['format' => 1, 'schemaVersion' => 1, 'nodeId' => 'auth-test', 'locale' => 'ru', 'slug' => 'auth-test', 'seo' => [], 'slots' => []];

        // 1. Omitting Principal raises TypeError immediately (ArgumentCountError extends TypeError).
        foreach ([
            [$savePageSeo, 'handle', ['scope' => $ctx, 'patch' => $patch]],
            [$importRevision, 'handle', ['scope' => $ctx, 'revision' => 1, 'envelope' => $envelope, 'source' => 'test']],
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
                $savePageSeo->handle($ctx, $deniedPrincipal, $patch);
                self::fail('Expected 403 ContentException from SavePageSeo::handle().');
            } catch (ContentException $e) {
                self::assertSame(403, $e->httpStatus);
            }

            try {
                $importRevision->handle($ctx, $deniedPrincipal, 1, $envelope, 'test');
                self::fail('Expected 403 ContentException from ImportRevision::handle().');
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

        // 3. Real granted site owner succeeds across SavePageSeo, ImportRevision, and UpdateSeoMetaOperation.
        $saved = $savePageSeo->handle($ctx, $owner, $patch);
        self::assertSame(2, $saved->version);

        $importRevision->handle($ctx, $owner, 1, $envelope, 'test');
        self::assertSame(1, DB::table('cms_revisions')->where('document_id', $docId)->count());

        $seo = $updateSeo->handle($ctx, 'store.product', $docId, 'ru', ['metaTitle' => 'Allowed SEO'], 0, $owner);
        self::assertSame(1, $seo['version']);
    }
}
