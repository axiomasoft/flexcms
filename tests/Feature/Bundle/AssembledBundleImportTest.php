<?php

declare(strict_types=1);

namespace Tests\Feature\Bundle;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Bundle\SiteBundle\BundleAccess;
use Flex\Bundle\SiteBundle\BundleManifestV2;
use Flex\Bundle\SiteBundle\SiteBundleExporter;
use Flex\Bundle\SiteBundle\SiteBundleImporter;
use Flex\Content\Blueprints\BlueprintRepository;
use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Blueprints\Field;
use Flex\Content\Blueprints\TypeDefinition;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Forms\Data\NewForm;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\SettingsScope;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\RouteEntry;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Redirects\RedirectRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\SeedDocuments;
use Tests\Support\TestEnvironment;
use ZipArchive;

/**
 * R-20 assembled PG17 verification (zero container doubles):
 * - A child process killed after `documents` leaves a restartable job with persisted ID map
 *   and completed sections; retrying completes without duplicates or changed remapped IDs.
 * - A mid-run failure rolls back the failing section atomically and resumes cleanly.
 * - An oversized archive (even highly compressible) is refused before any DB write.
 */
final class AssembledBundleImportTest extends AssembledAppTestCase
{
    private string $tmpDir = '';

    private string $approvedDigest = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('database.connections.pgsql', ['search_path' => self::SCHEMA.', public, pg_temp'] + TestEnvironment::pgConnectionConfig());
        $this->app->make('db')->purge('pgsql');
        DB::statement('SET search_path TO '.self::SCHEMA.', public, pg_temp');

        $this->tmpDir = sys_get_temp_dir().'/flexcms_r20_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir.'/storage', 0700, true);
        mkdir($this->tmpDir.'/tmp', 0700, true);

        $this->app['config']->set('filesystems.default', 'local');
        $this->app['config']->set('filesystems.disks.local.driver', 'local');
        $this->app['config']->set('filesystems.disks.local.root', $this->tmpDir.'/storage');
        $this->app['config']->set('vaulter-media.disk', 'local');
        $this->app->forgetInstance('filesystem');

        $root = dirname(__DIR__, 3);
        foreach ([
            'core/foundation/database/migrations/tenant',
            'extra/vendors/vaulter/packages/media/database/migrations',
            'core/dam/database/migrations/tenant',
            'packages/content/database/migrations/tenant',
            'packages/media/database/migrations',
            'packages/publication/database/migrations/tenant',
            'packages/forms/database/migrations',
            'packages/bundle/database/migrations',
        ] as $path) {
            self::assertDirectoryExists($root.'/'.$path);
            self::assertSame(0, Artisan::call('migrate', ['--path' => $root.'/'.$path, '--realpath' => true, '--force' => true]), Artisan::output());
        }
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    public function test_killed_process_after_documents_completes_on_retry_without_duplicates(): void
    {
        $owner = $this->createStaff();
        $sourceSiteId = $this->siteId;
        $targetSiteId = $this->createSite('target');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $sourceSiteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $targetSiteId);

        $archivePath = $this->seedAndExportSourceSite($sourceSiteId, $owner);

        // Spawn a real child PHP process that kills itself with SIGKILL right after `documents` commits.
        $childScript = $this->tmpDir.'/kill_after_documents.php';
        $childPayload = $this->tmpDir.'/child_config.json';
        file_put_contents($childPayload, json_encode([
            'root' => dirname(__DIR__, 3),
            'schema' => self::SCHEMA,
            'storageRoot' => $this->tmpDir.'/storage',
            'installationId' => $this->installationId,
            'siteId' => $targetSiteId,
            'actorId' => $owner->id,
            'archivePath' => $archivePath,
            'digest' => $this->approvedDigest,
        ], JSON_THROW_ON_ERROR));

        file_put_contents($childScript, <<<'PHP'
<?php
declare(strict_types=1);

$cfg = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
require $cfg['root'].'/vendor/autoload.php';

$app = require $cfg['root'].'/bootstrap/app.php';
$app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, static function ($app) use ($cfg): void {
    $app['config']->set('flexcms.installation_id', $cfg['installationId']);
    $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
    $app['config']->set('cache.default', 'array');
    $app['config']->set('database.default', 'pgsql');
    $app['config']->set('database.connections.pgsql', ['search_path' => $cfg['schema'].', public, pg_temp'] + \Tests\Support\TestEnvironment::pgConnectionConfig());
    $app['config']->set('filesystems.default', 'local');
    $app['config']->set('filesystems.disks.local.driver', 'local');
    $app['config']->set('filesystems.disks.local.root', $cfg['storageRoot']);
    $app['config']->set('vaulter-media.disk', 'local');
});
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->forgetInstance('filesystem');

$ctx = new \Flex\Foundation\Context\ExecutionContext(
    installationId: $cfg['installationId'],
    tenantId: $cfg['installationId'],
    isolationMode: \Tenant\Enums\IsolationMode::Single,
    scope: new \Flex\Foundation\Context\ScopeDimension($cfg['installationId'], 'site', $cfg['siteId']),
    locale: 'ru',
    channel: 'web',
    restoreEpoch: str_repeat('0', 64),
    appId: \Flex\Foundation\Context\ExecutionContext::defaultAppIdForInstallation($cfg['installationId']),
);
$app->make(\Flex\Foundation\Context\ContextStateHolder::class)->bind($ctx);

$actor = \Flex\Identity\Models\StaffUser::query()->findOrFail($cfg['actorId']);
$importer = $app->make(\Flex\Bundle\SiteBundle\SiteBundleImporter::class);

$importer->importFromArchive(
    $ctx,
    $actor,
    $cfg['archivePath'],
    approvedDigest: $cfg['digest'],
    afterSection: static function (string $section): void {
        if ($section === 'documents') {
            if (function_exists('posix_kill')) {
                posix_kill(getmypid(), 9);
            }
            exit(137);
        }
    },
);
PHP);

        $env = getenv();
        $env['TMPDIR'] = $this->tmpDir.'/tmp';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, $childScript, $childPayload], $descriptors, $pipes, dirname(__DIR__, 3), $env);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        self::assertNotSame(0, $exitCode, "Expected killed child process to exit non-zero. stdout={$stdout} stderr={$stderr}");

        // Verify persisted incomplete job & checkpoint right after kill.
        $targetJobs = DB::table('bnd_jobs')->where('site_id', $targetSiteId)->where('direction', 'import')->get();
        self::assertCount(1, $targetJobs);
        $killedJob = $targetJobs->first();
        self::assertNotNull($killedJob);
        self::assertSame('running', $killedJob->status);
        self::assertIsString($killedJob->job_id);
        $killedJobId = $killedJob->job_id;

        self::assertIsString($killedJob->report);
        $reportData = json_decode($killedJob->report, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($reportData);
        self::assertIsArray($reportData['privateCheckpoint'] ?? null);
        $checkpoint = $reportData['privateCheckpoint'];
        self::assertEqualsCanonicalizing(['blueprints', 'media', 'documents'], array_keys($checkpoint['completedSections']));
        self::assertCount(3, $checkpoint['idMap']['document']);
        self::assertCount(1, $checkpoint['idMap']['file']);

        $docIdsAfterKill = DB::table('cms_documents')->where('site_id', $targetSiteId)->orderBy('document_id')->pluck('document_id')->all();
        $fileIdsAfterKill = DB::table('med_files')->where('scope_id', $targetSiteId)->orderBy('id')->pluck('id')->all();
        self::assertCount(3, $docIdsAfterKill);
        self::assertCount(1, $fileIdsAfterKill);
        self::assertSame(0, DB::table('cms_revisions')->where('site_id', $targetSiteId)->count());
        self::assertSame(0, DB::table('pub_releases')->where('site_id', $targetSiteId)->count());

        // Retry WITHOUT passing $jobId: importer must auto-resume the incomplete job for this bundle digest.
        $this->enterSite($targetSiteId);
        $targetCtx = $this->app->make(ExecutionContext::class);
        $importer = $this->app->make(SiteBundleImporter::class);
        $report = $importer->importFromArchive($targetCtx, $owner, $archivePath, approvedDigest: $this->approvedDigest);

        self::assertSame($killedJobId, $report->jobId);
        self::assertTrue($report->referenceMultisetVerified);
        self::assertSame(1, $report->blueprintsImported);
        self::assertSame(1, $report->mediaFilesImported);
        self::assertSame(3, $report->documentsImported);
        self::assertSame(3, $report->revisionsImported);
        self::assertSame(1, $report->placementsImported);
        self::assertSame(1, $report->formsImported);
        self::assertSame(1, $report->redirectsImported);
        self::assertSame(1, $report->settingsImported);
        self::assertSame(1, $report->releaseNo);

        // Verify exact same remapped UUIDs preserved and zero duplicates across all tables.
        self::assertSame($docIdsAfterKill, DB::table('cms_documents')->where('site_id', $targetSiteId)->orderBy('document_id')->pluck('document_id')->all());
        self::assertSame($fileIdsAfterKill, DB::table('med_files')->where('scope_id', $targetSiteId)->orderBy('id')->pluck('id')->all());
        self::assertSame(1, DB::table('cms_blueprints')->where('installation_id', $this->installationId)->count());
        self::assertSame(1, DB::table('med_files')->where('scope_id', $targetSiteId)->count());
        self::assertSame(3, DB::table('cms_documents')->where('site_id', $targetSiteId)->count());
        self::assertSame(3, DB::table('cms_document_variants')->where('site_id', $targetSiteId)->count());
        self::assertSame(3, DB::table('cms_revisions')->where('site_id', $targetSiteId)->count());
        self::assertSame(3, DB::table('cms_references')->where('site_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('cms_med_placements')->where('site_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('frm_forms')->where('site_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('pub_redirects')->where('site_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('sys_settings')->where('scope_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('pub_releases')->where('site_id', $targetSiteId)->count());
        self::assertSame(3, DB::table('pub_routes')->where('site_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('bnd_jobs')->where('site_id', $targetSiteId)->where('direction', 'import')->count());
        self::assertCount(count(BundleManifestV2::SECTIONS) + 1, $this->app->make(BundleJobRepository::class)->listCursors($report->jobId));

        $completedJob = $this->app->make(BundleJobRepository::class)->findJob($report->jobId);
        self::assertNotNull($completedJob);
        self::assertSame('completed', $completedJob->status);

        // Re-running with the completed jobId is idempotent and creates zero duplicates.
        $replay = $importer->importFromArchive($targetCtx, $owner, $archivePath, $report->jobId, approvedDigest: $this->approvedDigest);
        self::assertSame($report->jobId, $replay->jobId);
        self::assertSame($report->documentIdMap, $replay->documentIdMap);
        self::assertSame($report->fileIdMap, $replay->fileIdMap);
        self::assertSame(3, DB::table('cms_documents')->where('site_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('pub_releases')->where('site_id', $targetSiteId)->count());
    }

    public function test_mid_run_failure_preserves_checkpoint_and_rejects_mismatched_bundle_on_resume(): void
    {
        $owner = $this->createStaff();
        $sourceSiteId = $this->siteId;
        $targetSiteId = $this->createSite('target-resume');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $sourceSiteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $targetSiteId);

        $archivePath = $this->seedAndExportSourceSite($sourceSiteId, $owner);
        $this->enterSite($targetSiteId);
        $targetCtx = $this->app->make(ExecutionContext::class);
        $importer = $this->app->make(SiteBundleImporter::class);

        try {
            $importer->importFromArchive(
                $targetCtx,
                $owner,
                $archivePath,
                approvedDigest: $this->approvedDigest,
                afterSection: static function (string $section): void {
                    if ($section === 'media') {
                        throw new RuntimeException('simulated_crash_after_media');
                    }
                },
            );
            self::fail('Expected RuntimeException after media.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_crash_after_media', $e->getMessage());
        }

        $failedJob = $this->app->make(BundleJobRepository::class)->findIncompleteImportJob($targetCtx, $importer->verifyArchive($archivePath)['manifest']->bundleDigest);
        self::assertNotNull($failedJob);
        self::assertSame('failed', $failedJob->status);
        self::assertSame('private', DB::table('med_files')->where('scope_id', $targetSiteId)->value('visibility'));
        self::assertIsArray($failedJob->report['privateCheckpoint'] ?? null);

        // Resuming the same jobId with a different bundle archive must fail closed with 409.
        $otherSiteId = $this->createSite('other-source');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $otherSiteId);
        $otherArchive = $this->tmpDir.'/other-bundle.zip';
        $this->enterSite($otherSiteId);
        $other = $this->app->make(SiteBundleExporter::class)->exportToArchive($this->app->make(ExecutionContext::class), $otherArchive);

        $this->enterSite($targetSiteId);
        try {
            $importer->importFromArchive($targetCtx, $owner, $otherArchive, $failedJob->jobId, approvedDigest: $other['manifest']->bundleDigest);
            self::fail('Expected job_bundle_mismatch.');
        } catch (BundleException $e) {
            self::assertSame('job_bundle_mismatch', $e->errorCode);
            self::assertSame(409, $e->status);
        }

        $jobs = $this->app->make(BundleJobRepository::class);
        $level = $jobs->db()->transactionLevel();
        $jobId = $failedJob->jobId;
        $resumed = [];
        try {
            $importer->importFromArchive(
                $targetCtx,
                $owner,
                $archivePath,
                $jobId,
                approvedDigest: $this->approvedDigest,
                afterSection: static function (string $section) use ($jobs, $jobId, $level, &$resumed): void {
                    self::assertSame($level, $jobs->db()->transactionLevel());
                    $job = $jobs->findJob($jobId);
                    self::assertNotNull($job);
                    $sections = $job->report['privateCheckpoint']['completedSections'] ?? null;
                    self::assertIsArray($sections);
                    self::assertArrayHasKey($section, $sections);
                    $resumed[] = $section;
                    if ($section === 'releases') {
                        self::assertSame('completed', $job->status);
                        throw new RuntimeException('lost_completion_response');
                    }
                },
            );
            self::fail('Expected response loss after the release commit.');
        } catch (RuntimeException $e) {
            self::assertSame('lost_completion_response', $e->getMessage());
        }

        self::assertSame(['documents', 'revisions', 'placements', 'forms', 'routes', 'settings', 'releases'], $resumed);
        $completed = $jobs->findJob($jobId);
        self::assertNotNull($completed);
        self::assertSame('completed', $completed->status);
        self::assertIsArray($completed->report);
        self::assertSame(1, $completed->report['releaseNo']);
        self::assertSame(1, $completed->report['mediaFiles']);
        self::assertSame(3, $completed->report['documents']);
        self::assertSame($failedJob->report['privateCheckpoint']['idMap']['file'], $completed->report['privateCheckpoint']['idMap']['file']);

        // Replaying the same completed job must not run even an empty section.
        $report = $importer->importFromArchive(
            $targetCtx,
            $owner,
            $archivePath,
            $jobId,
            approvedDigest: $this->approvedDigest,
            afterSection: static fn (string $section): never => self::fail("Replayed {$section}"),
        );
        self::assertSame($completed->report['privateCheckpoint']['idMap']['document'], $report->documentIdMap);
        self::assertSame($completed->report, $jobs->findJob($jobId)?->report);
        self::assertSame($failedJob->jobId, $report->jobId);
        self::assertSame(1, $report->releaseNo);
        self::assertSame(1, DB::table('med_files')->where('scope_id', $targetSiteId)->count());
        self::assertSame(3, DB::table('cms_documents')->where('site_id', $targetSiteId)->count());
        self::assertSame(1, DB::table('pub_releases')->where('site_id', $targetSiteId)->count());
    }

    public function test_a_completed_job_without_a_terminal_checkpoint_cannot_be_replayed(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('old-report');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $target);
        $archive = $this->seedAndExportSourceSite($this->siteId, $owner);
        $this->enterSite($target);
        $ctx = $this->app->make(ExecutionContext::class);
        $importer = $this->app->make(SiteBundleImporter::class);
        $jobs = $this->app->make(BundleJobRepository::class);
        $job = $jobs->createJob($ctx, 'import', $importer->verifyArchive($archive)['manifest']->bundleDigest);
        // Older writers kept counts and the release number, but no remapped identifiers.
        $jobs->markCompleted($job->jobId, [
            'blueprints' => 1, 'mediaFiles' => 1, 'documents' => 3, 'revisions' => 3,
            'placements' => 1, 'forms' => 1, 'redirects' => 1, 'settings' => 1,
            'releaseNo' => 1, 'referenceMultisetVerified' => true,
        ]);
        $completed = $jobs->findJob($job->jobId);
        try {
            $importer->importFromArchive($ctx, $owner, $archive, $job->jobId, approvedDigest: $this->approvedDigest);
            self::fail('A summary cannot reconstruct the original ID map.');
        } catch (BundleException $failure) {
            self::assertSame('checkpoint_unavailable', $failure->errorCode);
            self::assertSame(409, $failure->status);
        }
        self::assertEquals($completed, $jobs->findJob($job->jobId));
        self::assertSame(0, DB::table('cms_documents')->where('site_id', $target)->count());
    }

    public function test_a_partial_import_with_only_legacy_cursors_cannot_allocate_new_ids(): void
    {
        $this->enterSite($this->siteId);
        $ctx = $this->app->make(ExecutionContext::class);
        $jobs = $this->app->make(BundleJobRepository::class);
        $digest = hash('sha256', 'partial');
        $job = $jobs->createJob($ctx, 'import', $digest, 'running');
        $jobs->recordCursor($job->jobId, 'documents', 'old-document');
        $jobs->markFailed($job->jobId, 'interrupted');
        $before = $jobs->findJob($job->jobId);

        foreach ([$job->jobId, null] as $requested) {
            try {
                $jobs->requireOrStartJob($ctx, 'import', $requested, $digest);
                self::fail('A cursor cannot restore the remapped document IDs.');
            } catch (BundleException $failure) {
                self::assertSame('checkpoint_unavailable', $failure->errorCode);
                self::assertSame(409, $failure->status);
            }
            self::assertEquals($before, $jobs->findJob($job->jobId));
        }

        // A crash before the first checkpoint or cursor leaves no section to replay.
        $empty = $jobs->createJob($ctx, 'import', hash('sha256', 'empty'));
        self::assertSame($empty->jobId, $jobs->requireOrStartJob($ctx, 'import', $empty->jobId, $empty->bundleSha256)->jobId);
    }

    public function test_route_cursor_cannot_split_a_utf8_character_at_the_byte_limit(): void
    {
        $this->enterSite($this->siteId);
        $jobs = $this->app->make(BundleJobRepository::class);
        $job = $jobs->createJob($this->app->make(ExecutionContext::class), 'import');
        $cursor = $jobs->recordCursor($job->jobId, 'routes', 'ru:/a'.str_repeat('я', 130));
        self::assertSame('ru:/a'.str_repeat('я', 125), $cursor->cursorKey);
    }

    public function test_import_rechecks_write_permission_after_waiting_for_the_grant_lock(): void
    {
        $staff = $this->createStaff();
        $this->enterSite($this->siteId);
        $ctx = $this->app->make(ExecutionContext::class);
        $access = $this->app->make(BundleAccess::class);
        $site = AssignmentScopeRef::of('site', $this->siteId);
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        foreach (['bundle.import', 'media.asset.read', 'cms.document.publish', 'cms.publication.publish'] as $right) {
            $grants->grantPermission($right, on: $site);
        }
        $expiry = new DateTimeImmutable('+1 hour');
        $grants->grantPermission('cms.document.write', on: $site, until: $expiry);
        DB::transaction(static fn () => $access->assertImport($ctx, $staff, publish: true));

        // Model the moment a blocked grant read returns, without sleeping in CI.
        $waited = false;
        DB::listen(function (QueryExecuted $query) use (&$waited, $expiry): void {
            if (! $waited && str_contains($query->sql, 'azg_panel_state') && str_contains(strtolower($query->sql), 'for share')) {
                $waited = true;
                $this->travelTo($expiry->modify('+1 second'));
            }
        });
        try {
            DB::transaction(static fn () => $access->assertImport($ctx, $staff, publish: true));
            self::fail('An expired write permission must block the import after the lock wait.');
        } catch (BundleException $failure) {
            self::assertTrue($waited);
            self::assertSame('forbidden', $failure->errorCode);
            self::assertSame(403, $failure->status);
        } finally {
            $this->travelBack();
        }
    }

    public function test_legacy_graph_import_never_confirms_images_and_rechecks_the_actor_on_retry(): void
    {
        $owner = $this->createStaff();
        $reader = $this->createStaff();
        $target = $this->createSite('legacy');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $archive = $this->seedAndExportSourceSite($this->siteId, $owner);
        $this->enterSite($target);
        $ctx = $this->app->make(ExecutionContext::class);
        $importer = $this->app->make(SiteBundleImporter::class);
        self::assertSame(1, Artisan::call('flex:bundle:import', [
            'archive' => $archive, '--actor' => $owner->principalId(), '--json' => true,
        ]));
        $response = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($response);
        self::assertSame('unapproved_bundle', $response['code']);
        foreach ([null, str_repeat('0', 64)] as $digest) {
            try {
                $importer->importFromArchive($ctx, $owner, $archive, approvedDigest: $digest);
                self::fail('Archive integrity alone cannot authorize a release.');
            } catch (BundleException $failure) {
                self::assertSame('unapproved_bundle', $failure->errorCode);
            }
            self::assertSame(0, DB::table('bnd_jobs')->where('site_id', $target)->count());
        }
        $cursorQueries = 0;
        DB::listen(static function (QueryExecuted $query) use (&$cursorQueries): void {
            if (str_contains($query->sql, 'bnd_cursors')) {
                $cursorQueries++;
            }
        });
        $report = $importer->importFromArchive($ctx, $owner, $archive, approvedDigest: $this->approvedDigest);
        // One upsert and receipt per section, including policy and the placement update of media.
        self::assertSame(3, $report->documentsImported);
        self::assertSame(3, $report->revisionsImported);
        self::assertGreaterThan(0, $cursorQueries);
        self::assertLessThanOrEqual(20, $cursorQueries, 'V2 cursor SQL must scale with sections, not objects.');

        $cursorQueries = 0;
        $replay = $importer->importFromArchive($ctx, $owner, $archive, $report->jobId, approvedDigest: $this->approvedDigest);
        self::assertEquals($report, $replay);
        self::assertSame(0, $cursorQueries, 'Completed jobs use the saved checkpoint.');
        try {
            $importer->importFromArchive($ctx, $owner, $archive, approvedDigest: $this->approvedDigest);
            self::fail('Missing job on a published destination must fail before writing another section.');
        } catch (BundleException $failure) {
            self::assertSame('target_site_not_empty', $failure->errorCode);
        }
        self::assertSame(1, DB::table('bnd_jobs')->where('site_id', $target)->count());
        self::assertSame(1, DB::table('med_files')->where('scope_id', $target)->count());
        $placement = DB::table('cms_med_placements')->where('site_id', $target)->sole();
        self::assertSame('cms.page', $placement->owner_kind);
        self::assertNull($placement->first_published_at);
        self::assertSame('private', DB::table('med_files')->where('scope_id', $target)->value('visibility'));
        $releases = $this->app->make(ReleaseRepository::class);
        self::assertSame([], $releases->load($ctx, $releases->head($ctx))?->placements);
        try {
            $importer->importFromArchive($ctx, $reader, $archive, $report->jobId, approvedDigest: $this->approvedDigest);
            self::fail('A completed job still requires current import permission.');
        } catch (BundleException $failure) {
            self::assertSame(403, $failure->status);
        }
        self::assertSame(0, $cursorQueries, 'Denied retries must not touch the section cursors.');
        $jobs = $this->app->make(BundleJobRepository::class);
        // Export order is by handle for documents and by source UUID for these single revisions.
        $weekly = DB::table('cms_documents')->where('site_id', $this->siteId)->where('handle', 'weekly')->value('document_id');
        self::assertIsString($weekly);
        self::assertSame($weekly, $jobs->findCursor($report->jobId, 'documents')?->cursorKey);
        self::assertNotEmpty($report->documentIdMap);
        self::assertSame(max(array_keys($report->documentIdMap)).':ru:r1', $jobs->findCursor($report->jobId, 'revisions')?->cursorKey);
        self::assertSame('placement:'.array_key_first($report->placementIdMap), $jobs->findCursor($report->jobId, 'media')?->cursorKey);
        self::assertSame(1, DB::table('pub_releases')->where('site_id', $target)->count());
    }

    public function test_partial_or_completed_import_cannot_use_an_incomplete_map_or_revoked_staff(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('interrupted');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $archive = $this->seedAndExportSourceSite($this->siteId, $owner);
        $this->enterSite($target);
        $ctx = $this->app->make(ExecutionContext::class);
        $importer = $this->app->make(SiteBundleImporter::class);
        $jobs = $this->app->make(BundleJobRepository::class);
        try {
            $importer->importFromArchive($ctx, $owner, $archive, afterSection: static function (string $section) use ($owner): void {
                if ($section === 'media') {
                    StaffUser::query()->whereKey($owner->id)->update(['is_active' => false]);
                }
            }, approvedDigest: $this->approvedDigest);
            self::fail('Revocation after media must prevent further sections.');
        } catch (BundleException $failure) {
            self::assertSame(403, $failure->status);
        }
        $job = $jobs->findIncompleteImportJob($ctx, $this->approvedDigest);
        self::assertNotNull($job);
        self::assertSame(0, DB::table('cms_documents')->where('site_id', $target)->count());
        self::assertSame('private', DB::table('med_files')->where('scope_id', $target)->value('visibility'));
        StaffUser::query()->whereKey($owner->id)->update(['is_active' => true]);
        foreach ([0, 1] as $published) {
            $original = $jobs->findJob($job->jobId)?->report;
            self::assertIsArray($original);
            $broken = $original;
            unset($broken['privateCheckpoint']['idMap']['file']);
            $query = DB::table('bnd_jobs')->where('job_id', $job->jobId);
            $query->update(['report' => json_encode($broken, JSON_THROW_ON_ERROR)]);
            try {
                $importer->importFromArchive($ctx, $owner, $archive, $job->jobId, approvedDigest: $this->approvedDigest);
                self::fail('A cursor or partial ID map cannot restore an import.');
            } catch (BundleException $error) {
                self::assertSame('checkpoint_unavailable', $error->errorCode);
            }
            self::assertSame($published, DB::table('pub_releases')->where('site_id', $target)->count());
            $query->update(['report' => json_encode($original, JSON_THROW_ON_ERROR)]);
            $report = $importer->importFromArchive($ctx, $owner, $archive, $job->jobId, approvedDigest: $this->approvedDigest);
            self::assertSame(1, $report->releaseNo);
        }
    }

    public function test_visibility_change_after_media_blocks_publication_and_replay_until_reconciled(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('visibility');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $archive = $this->seedAndExportSourceSite($this->siteId, $owner);
        $this->enterSite($target);
        $ctx = $this->app->make(ExecutionContext::class);
        $jobs = $this->app->make(BundleJobRepository::class);
        $assets = $this->app->make(AssetManager::class);
        $importer = $this->app->make(SiteBundleImporter::class);
        $job = $jobs->createJob($ctx, 'import', $this->approvedDigest);
        $file = static function () use ($target): string {
            $id = DB::table('med_files')->where('scope_id', $target)->value('id');
            self::assertIsString($id);

            return $id;
        };
        $change = static function (string $section) use ($ctx, $assets, $file): void {
            if ($section === 'settings') {
                $assets->setVisibility($ctx, $file(), AssetVisibility::Public);
            }
        };
        foreach ([0, 0, 1] as $expected) {
            try {
                $importer->importFromArchive($ctx, $owner, $archive, $job->jobId, $change, $this->approvedDigest);
                self::fail('An earlier media checkpoint cannot guarantee a private copy.');
            } catch (BundleException $failure) {
                self::assertSame('unsafe_imported_file', $failure->errorCode);
            }
            self::assertSame($expected, DB::table('pub_releases')->where('site_id', $target)->count());
            self::assertSame(0, DB::table('cms_med_placements')->where('site_id', $target)->whereNotNull('first_published_at')->count());
            if ($change !== null) {
                $change = null;

                continue;
            }
            if ($expected === 0) {
                $assets->setVisibility($ctx, $file(), AssetVisibility::Private);
                $report = $importer->importFromArchive($ctx, $owner, $archive, $job->jobId, approvedDigest: $this->approvedDigest);
                self::assertSame(1, $report->releaseNo);
                self::assertTrue($assets->delete($ctx, $file()));
            }
        }
        self::assertSame('completed', $jobs->findJob($job->jobId)?->status);
    }

    public function test_a_missing_media_reference_blocks_the_legacy_graph_before_any_write(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('missing-file');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $this->seedAndExportSourceSite($this->siteId, $owner);
        $source = $this->app->make(ExecutionContext::class);
        $file = DB::table('med_files')->where('scope_id', $this->siteId)->value('id');
        self::assertIsString($file);
        self::assertTrue($this->app->make(AssetManager::class)->delete($source, $file));
        $archive = $this->tmpDir.'/deleted.zip';
        $export = $this->app->make(SiteBundleExporter::class)->exportToArchive($source, $archive);

        $this->enterSite($target);
        try {
            $this->app->make(SiteBundleImporter::class)->importFromArchive(
                $this->app->make(ExecutionContext::class), $owner, $archive, approvedDigest: $export['manifest']->bundleDigest,
            );
            self::fail('An unmapped reference could pick a local file with the same UUID.');
        } catch (BundleException $failure) {
            self::assertSame('missing_remapped_file', $failure->errorCode);
        }
        self::assertSame(0, DB::table('bnd_jobs')->where('site_id', $target)->count());
    }

    public function test_graph_import_cannot_grant_itself_svg_upload_permission(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('unsupported-svg');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $this->enterSite($this->siteId);
        $source = $this->app->make(ExecutionContext::class);
        $this->app->make(AssetManager::class)->upload($source, new AssetUpload(
            'svg', 'logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><circle cx="10" cy="10" r="8"/></svg>',
            'image/svg+xml', hasSvgPermission: true,
        ));
        $archive = $this->tmpDir.'/svg.zip';
        $export = $this->app->make(SiteBundleExporter::class)->exportToArchive($source, $archive);
        $this->enterSite($target);
        try {
            $this->app->make(SiteBundleImporter::class)->importFromArchive(
                $this->app->make(ExecutionContext::class), $owner, $archive, approvedDigest: $export['manifest']->bundleDigest,
            );
            self::fail('V2 must reject SVG before staging the import job.');
        } catch (BundleException $failure) {
            self::assertSame('unsupported_bundle_media', $failure->errorCode);
        }
        self::assertSame(0, DB::table('bnd_jobs')->where('site_id', $target)->count());
        self::assertSame(0, DB::table('med_files')->where('scope_id', $target)->count());
    }

    public function test_a_public_upload_receipt_cannot_be_reused_for_private_import(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('old-upload');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $archive = $this->seedAndExportSourceSite($this->siteId, $owner);
        $file = DB::table('med_files')->where('scope_id', $this->siteId)->value('id');
        self::assertIsString($file);
        $this->enterSite($target);
        $ctx = $this->app->make(ExecutionContext::class);
        $job = $this->app->make(BundleJobRepository::class)->createJob($ctx, 'import', $this->approvedDigest);
        $this->app->make(AssetManager::class)->upload($ctx, new AssetUpload(
            "bundle-{$job->jobId}-{$file}", 'legacy.jpg', $this->makeJpeg(), 'image/jpeg', 'image',
        ));

        try {
            $this->app->make(SiteBundleImporter::class)->importFromArchive(
                $ctx, $owner, $archive, $job->jobId, approvedDigest: $this->approvedDigest,
            );
            self::fail('An existing public file cannot become an imported private asset.');
        } catch (BundleException $failure) {
            self::assertSame('unsafe_imported_file', $failure->errorCode);
        }
        self::assertSame(0, DB::table('cms_documents')->where('site_id', $target)->count());
        self::assertSame(0, DB::table('pub_releases')->where('site_id', $target)->count());
    }

    public function test_an_old_failure_cannot_overwrite_another_attempts_checkpoint(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('race');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $archive = $this->seedAndExportSourceSite($this->siteId, $owner);
        $this->enterSite($target);
        $ctx = $this->app->make(ExecutionContext::class);
        $jobs = $this->app->make(BundleJobRepository::class);
        $importer = $this->app->make(SiteBundleImporter::class);
        $job = $jobs->createJob($ctx, 'import', $this->approvedDigest);

        try {
            $importer->importFromArchive($ctx, $owner, $archive, $job->jobId,
                afterSection: function (string $section) use ($jobs, $importer, $job, $ctx, $owner, $archive): void {
                    if ($section !== 'blueprints') {
                        return;
                    }
                    // A second attempt commits more work before the older failure is reported.
                    try {
                        $importer->importFromArchive($ctx, $owner, $archive, $job->jobId,
                            afterSection: static fn (string $step): never => throw new RuntimeException($step),
                            approvedDigest: $this->approvedDigest,
                        );
                    } catch (RuntimeException $error) {
                        self::assertSame('media', $error->getMessage());
                    }
                    $jobs->markRunning($job->jobId);
                    throw new RuntimeException('late_failure');
                }, approvedDigest: $this->approvedDigest);
            self::fail('Expected late failure.');
        } catch (RuntimeException $error) {
            self::assertSame('late_failure', $error->getMessage());
        }
        $active = $jobs->findJob($job->jobId);
        self::assertSame('running', $active?->status);
        self::assertSame(1, $active?->report['privateCheckpoint']['completedSections']['media']['count'] ?? null);
        $report = $importer->importFromArchive($ctx, $owner, $archive, $job->jobId, approvedDigest: $this->approvedDigest);
        self::assertSame(1, $report->releaseNo);
        self::assertSame(1, DB::table('med_files')->where('scope_id', $target)->count());
    }

    public function test_a_newer_unpublished_revision_is_not_promoted_by_graph_import(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('unpublished');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $this->seedAndExportSourceSite($this->siteId, $owner);
        $ctx = $this->app->make(ExecutionContext::class);
        $home = DB::table('cms_documents')->where('site_id', $this->siteId)->where('handle', 'home')->value('document_id');
        self::assertIsString($home);
        (new SeedDocuments(DB::connection(), $owner->id))->sealed($ctx, $home, ['slug' => 'hidden']);
        $archive = $this->tmpDir.'/changed.zip';
        $export = $this->app->make(SiteBundleExporter::class)->exportToArchive($ctx, $archive);
        $this->enterSite($target);
        try {
            $this->app->make(SiteBundleImporter::class)->importFromArchive(
                $this->app->make(ExecutionContext::class), $owner, $archive, approvedDigest: $export['manifest']->bundleDigest,
            );
            self::fail('Unpublished revisions must not enter the destination release.');
        } catch (BundleException $failure) {
            self::assertSame('unverified_revisions', $failure->errorCode);
        }
        self::assertSame(0, DB::table('bnd_jobs')->where('site_id', $target)->count());
    }

    public function test_editor_upload_without_a_placement_cannot_be_imported_as_a_public_attachment(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('orphan');
        foreach ([$this->siteId, $target] as $site) {
            $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $site);
        }
        $this->enterSite($this->siteId);
        $source = $this->app->make(ExecutionContext::class);
        $this->app->make(AssetManager::class)->upload($source, new AssetUpload(
            'editor', 'orphan.jpg', $this->makeJpeg(), 'image/jpeg', 'page-image',
        ));
        $archive = $this->tmpDir.'/orphan.zip';
        $this->app->make(SiteBundleExporter::class)->exportToArchive($source, $archive);
        $this->enterSite($target);
        try {
            $this->app->make(SiteBundleImporter::class)->importFromArchive($this->app->make(ExecutionContext::class), $owner, $archive);
            self::fail('Missing placement data cannot authorize an editor upload.');
        } catch (BundleException $error) {
            self::assertSame('unverified_page_placement', $error->errorCode);
        }
        self::assertSame(0, DB::table('bnd_jobs')->where('site_id', $target)->count());
        self::assertSame(0, DB::table('med_files')->where('scope_id', $target)->count());
    }

    public function test_revoked_page_image_cannot_be_confirmed_again_by_import(): void
    {
        $owner = $this->createStaff();
        $target = $this->createSite('target');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $target);
        $archive = $this->seedAndExportSourceSite($this->siteId, $owner, 'page');
        $this->enterSite($target);

        try {
            $this->app->make(SiteBundleImporter::class)->importFromArchive($this->app->make(ExecutionContext::class), $owner, $archive);
            self::fail('An ID and a published flag cannot restore image permissions.');
        } catch (BundleException $error) {
            self::assertSame('unverified_page_placement', $error->errorCode);
            self::assertSame(422, $error->status);
        }
        foreach (['bnd_jobs', 'cms_med_placements', 'pub_releases', 'cms_documents'] as $table) {
            self::assertSame(0, DB::table($table)->where('site_id', $target)->count());
        }
        self::assertSame(0, DB::table('med_files')->where('scope_id', $target)->count());
    }

    public function test_oversized_archive_is_refused_before_any_write(): void
    {
        $owner = $this->createStaff();
        $targetSiteId = $this->createSite('oversized-target');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $targetSiteId);

        $this->app['config']->set('flexcms.bundle.max_unpacked_bytes', 65_536);
        $this->app['config']->set('flexcms.bundle.max_blob_bytes', 32_768);
        $this->app['config']->set('flexcms.bundle.max_section_bytes', 32_768);

        $oversizedZip = $this->tmpDir.'/oversized.zip';
        $zip = new ZipArchive;
        self::assertTrue($zip->open($oversizedZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        // Highly compressible 256 KiB payload (tiny zip file, exceeds declared unpacked limit).
        $zip->addFromString('manifest.json', '{}');
        $zip->addFromString('media/blobs/bomb.bin', str_repeat('A', 262_144));
        $zip->close();

        $this->enterSite($targetSiteId);
        $ctx = $this->app->make(ExecutionContext::class);
        $importer = $this->app->make(SiteBundleImporter::class);

        try {
            $importer->verifyArchive($oversizedZip);
            self::fail('Expected archive_size_limit_exceeded on verifyArchive.');
        } catch (BundleException $e) {
            self::assertSame('archive_size_limit_exceeded', $e->errorCode);
            self::assertSame(413, $e->status);
        }

        try {
            $importer->importFromArchive($ctx, $owner, $oversizedZip);
            self::fail('Expected archive_size_limit_exceeded on importFromArchive.');
        } catch (BundleException $e) {
            self::assertSame('archive_size_limit_exceeded', $e->errorCode);
            self::assertSame(413, $e->status);
        }

        self::assertSame(0, DB::table('bnd_jobs')->where('site_id', $targetSiteId)->count());
        self::assertSame(0, DB::table('bnd_cursors')->count());
        self::assertSame(0, DB::table('cms_blueprints')->where('installation_id', $this->installationId)->count());
        self::assertSame(0, DB::table('med_files')->where('scope_id', $targetSiteId)->count());
        self::assertSame(0, DB::table('cms_documents')->where('site_id', $targetSiteId)->count());
        self::assertSame(0, DB::table('cms_revisions')->where('site_id', $targetSiteId)->count());
        self::assertSame(0, DB::table('pub_releases')->where('site_id', $targetSiteId)->count());
    }

    private function seedAndExportSourceSite(string $sourceSiteId, StaffUser $owner, string $ownerKind = 'cms.page'): string
    {
        $this->enterSite($sourceSiteId);
        $s1 = $this->app->make(ExecutionContext::class);

        $blueprints = $this->app->make(BlueprintRepository::class);
        $compileType = $this->app->make(CompileType::class);
        $documents = $this->app->make(DocumentManager::class);
        $seed = new SeedDocuments(DB::connection(), $owner->id);
        $assets = $this->app->make(AssetManager::class);
        $placements = $this->app->make(PlacementRepository::class);
        $releases = $this->app->make(ReleaseRepository::class);
        $redirects = $this->app->make(RedirectRepository::class);
        $forms = $this->app->make(FormsRepository::class);
        $settings = $this->app->make(CascadeSettingsStore::class);

        $bpType = new TypeDefinition(
            typeKey: 'cms.article',
            package: 'flexcms/bundle',
            tablePrefix: 'ct',
            primaryTable: 'ct_article',
            schemaVersion: 1,
            fields: [Field::text('article.headline', 'headline', 160)->exposeAs('headline')],
            tables: ['ct_article'],
            indexes: [],
            constraints: [],
            views: [],
        );
        $blueprints->upsert($s1, 'article', $bpType, $compileType->handle($bpType)->lock, 'physical');

        $uploaded = $assets->upload($s1, new AssetUpload(
            requestKey: 'r20-hero',
            originalName: 'hero.jpg',
            bytes: $this->makeJpeg(),
            declaredMimeType: 'image/jpeg',
            kind: 'image',
            visibility: AssetVisibility::Public,
            altDefault: 'Hero',
            title: 'Hero image',
            uploadedBy: $owner->id,
        ));

        $homeId = (string) Str::uuid7();
        $weeklyId = (string) Str::uuid7();
        $deliveryId = (string) Str::uuid7();

        $documents->create($s1, new NewDocument(handle: 'home', kind: NodeKind::Page, locale: 'ru', slug: 'home', title: 'Home', documentId: $homeId, status: 'published'));
        $documents->create($s1, new NewDocument(handle: 'weekly', kind: NodeKind::Section, locale: 'ru', slug: 'weekly', title: 'Weekly', documentId: $weeklyId, status: 'published'));
        $documents->create($s1, new NewDocument(handle: 'delivery', kind: NodeKind::Page, locale: 'ru', slug: 'delivery', title: 'Delivery', blueprintKey: 'article', parentId: $homeId, documentId: $deliveryId, status: 'published'));

        $rHome = $seed->sealed($s1, $homeId, ['format' => 1, 'schemaVersion' => 1, 'slug' => 'home', 'slots' => []], 's1-home');

        $rWeekly = $seed->sealed($s1, $weeklyId, ['format' => 1, 'schemaVersion' => 1, 'values' => ['title' => 'Weekly']], 's1-weekly');

        $rDelivery = $seed->sealed($s1, $deliveryId, [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'slots' => [
                'main' => [
                    ['instance' => 'sec-1', 'type' => 'core.section-ref', 'schemaVersion' => 1, 'ref' => ['kind' => 'section', 'target' => $weeklyId]],
                    ['instance' => 'sec-2', 'type' => 'core.section-ref', 'schemaVersion' => 1, 'ref' => ['kind' => 'section', 'target' => $weeklyId]],
                    ['instance' => 'img-1', 'type' => 'core.text-media', 'schemaVersion' => 1, 'overrides' => ['image' => ['fileRef' => $uploaded->id, 'alt' => 'Hero']]],
                ],
            ],
        ], 's1-delivery');

        $slot = $ownerKind === 'page' ? 'p1:1:ru:img-1:image' : 'img-1';
        $placementId = $placements->recordPlacement($s1, $uploaded->id, 1, $ownerKind, $deliveryId, $slot, AssetVisibility::Public, markPublished: true);
        if ($ownerKind === 'page') {
            self::assertSame(1, $placements->markRevoked($s1, $placementId));
        }

        $routeEntries = [
            new RouteEntry($sourceSiteId, 'ru', 1, '/', 'cms.content', $homeId, 'canonical', true, 1),
            new RouteEntry($sourceSiteId, 'ru', 1, '/delivery', 'cms.content', $deliveryId, 'canonical', true, 1),
            new RouteEntry($sourceSiteId, 'ru', 1, '/old-delivery', 'cms.content', $deliveryId, 'redirect', false, 1),
        ];
        $routeMap = new RouteMap($routeEntries, ['/' => 'ru', '/delivery' => 'ru', '/old-delivery' => 'ru'], 's1.test', [], [], [], str_repeat('1', 64));
        $manifestS1 = Manifest::create(
            $this->installationId,
            $sourceSiteId,
            'ru',
            1,
            null,
            'b1',
            'agency',
            [$homeId => ['ru' => $rHome['revision']], $weeklyId => ['ru' => $rWeekly['revision']], $deliveryId => ['ru' => $rDelivery['revision']]],
            $routeEntries,
            placements: [$placementId],
            canonicalDomain: 's1.test',
        );
        $releases->ensureHead($s1);
        $releases->insertRelease($s1, $manifestS1, 's1-r1', str_repeat('a', 64), $owner->id, str_repeat('b', 64), (string) Str::uuid7(), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $releases->insertRoutes($s1, 1, $routeMap);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        self::assertTrue($releases->advance($s1, new ExpectedHead(null), $manifestS1));

        $redirects->upsert($s1, '/legacy-url', '/delivery', 301, true, 'ru');
        $forms->createForm($s1, new NewForm('contact', 'Contact', ['fields' => ['email']], 90));
        $settings->put(SettingsScope::site($this->installationId, $sourceSiteId), 'brand', 'title', 'Site One', isSecret: false, publicSafe: true, autoload: true);
        $settings->put(SettingsScope::site($this->installationId, $sourceSiteId), 'brand', 'secret_token', 'do-not-export', isSecret: true, publicSafe: false, autoload: false);

        $archivePath = $this->tmpDir.'/s1-bundle.zip';
        $this->approvedDigest = $this->app->make(SiteBundleExporter::class)->exportToArchive($s1, $archivePath)['manifest']->bundleDigest;

        return $archivePath;
    }

    public function test_import_preserves_nested_menu_links_manifest_metadata_outbox_event_and_draft_edit(): void
    {
        $owner = $this->createStaff();
        $sourceSiteId = $this->siteId;
        $targetSiteId = $this->createSite('meta-target');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $sourceSiteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $targetSiteId);

        $this->enterSite($sourceSiteId);
        $s1 = ExecutionContext::fromScalarProjection(['locale' => 'fr'] + $this->app->make(ExecutionContext::class)->toScalarProjection());
        $documents = $this->app->make(DocumentManager::class);
        $seed = new SeedDocuments(DB::connection(), $owner->id);
        $releases = $this->app->make(ReleaseRepository::class);

        $homeId = (string) Str::uuid7();
        $childId = (string) Str::uuid7();
        $menuId = (string) Str::uuid7();
        $baseSecId = (string) Str::uuid7();
        $subSecId = (string) Str::uuid7();
        $uuidHandle = (string) Str::uuid7();

        $documents->create($s1, new NewDocument(handle: $uuidHandle, kind: NodeKind::Page, locale: 'fr', slug: 'accueil', title: 'Accueil', documentId: $homeId, status: 'published'));
        $documents->create($s1, new NewDocument(handle: 'tarifs', kind: NodeKind::Page, locale: 'fr', slug: 'tarifs', title: 'Tarifs', parentId: $homeId, documentId: $childId, status: 'published'));
        $documents->create($s1, new NewDocument(handle: 'nav', kind: NodeKind::Menu, locale: 'fr', slug: 'nav', title: 'Nav', documentId: $menuId, status: 'published'));
        $documents->create($s1, new NewDocument(handle: 'base-sec', kind: NodeKind::Section, locale: 'fr', slug: 'base-sec', title: 'Base Sec', documentId: $baseSecId, status: 'published'));
        $documents->create($s1, new NewDocument(handle: 'sub-sec', kind: NodeKind::Section, locale: 'fr', slug: 'sub-sec', title: 'Sub Sec', documentId: $subSecId, status: 'published'));

        $rHome = $seed->sealed($s1, $homeId, ['format' => 1, 'schemaVersion' => 1, 'slug' => 'accueil', 'slots' => []], 'm-home');
        $rChild = $seed->sealed($s1, $childId, ['format' => 1, 'schemaVersion' => 1, 'slug' => 'tarifs', 'slots' => []], 'm-child');
        $rMenu = $seed->sealed($s1, $menuId, [
            'format' => 1,
            'schemaVersion' => 1,
            'items' => [[
                'label' => 'Accueil',
                'nodeId' => $homeId,
                'children' => [['label' => 'Tarifs', 'nodeId' => $childId]],
            ]],
        ], 'm-menu');
        $rBaseSec = $seed->sealed($s1, $baseSecId, ['format' => 1, 'schemaVersion' => 1, 'values' => ['title' => 'Base']], 'm-base-sec');
        $rSubSec = $seed->sealed($s1, $subSecId, ['format' => 1, 'schemaVersion' => 1, 'values' => ['preset' => $baseSecId, 'title' => 'Sub']], 'm-sub-sec');

        $routeEntries = [
            new RouteEntry($sourceSiteId, 'fr', 1, '/fr', 'cms.content', $homeId, 'canonical', true, 1),
        ];
        $routeMap = new RouteMap($routeEntries, ['/fr' => 'fr'], 's1.fr', ['www.s1.fr'], ['/reserved'], [], str_repeat('2', 64));
        $manifestS1 = Manifest::create(
            installationId: $this->installationId,
            siteId: $sourceSiteId,
            locale: 'fr',
            releaseNo: 1,
            baseReleaseNo: null,
            release: 'b1',
            theme: 'agency',
            documents: [
                strtoupper($homeId) => ['fr' => $rHome['revision']],
                $childId => ['fr' => $rChild['revision']],
                $menuId => ['fr' => $rMenu['revision']],
                $baseSecId => ['fr' => $rBaseSec['revision']],
                $subSecId => ['fr' => $rSubSec['revision']],
            ],
            routes: $routeEntries,
            themeDefaults: ['core.heading' => ['text' => 'Bonjour']],
            reservedSubtrees: ['/reserved'],
            domainAliases: ['www.s1.fr'],
            canonicalDomain: 's1.fr',
            supportedLocales: ['fr', 'ru'],
        );
        $releases->ensureHead($s1);
        $releases->insertRelease($s1, $manifestS1, 's1-meta-r1', str_repeat('a', 64), $owner->id, str_repeat('b', 64), (string) Str::uuid7(), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $releases->insertRoutes($s1, 1, $routeMap);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        self::assertTrue($releases->advance($s1, new ExpectedHead(null), $manifestS1));

        $archivePath = $this->tmpDir.'/meta-bundle.zip';
        $digest = $this->app->make(SiteBundleExporter::class)->exportToArchive($s1, $archivePath)['manifest']->bundleDigest;

        $this->enterSite($targetSiteId);
        $targetCtx = $this->app->make(ExecutionContext::class);
        $beforeOutbox = DB::table('sys_outbox_events')->where('scope_id', $targetSiteId)->where('event_type', 'publication.released')->count();

        $report = $this->app->make(SiteBundleImporter::class)->importFromArchive($targetCtx, $owner, $archivePath, approvedDigest: $digest);
        self::assertSame(1, $report->releaseNo);

        $importedManifest = $releases->load($targetCtx, $releases->head($targetCtx));
        self::assertNotNull($importedManifest);
        self::assertSame(['fr', 'ru'], $importedManifest->supportedLocales);
        self::assertSame(['www.s1.fr'], $importedManifest->domainAliases);
        self::assertSame(['/reserved'], $importedManifest->reservedSubtrees);
        self::assertSame('Bonjour', $importedManifest->themeDefaults['core.heading']['text'] ?? null);
        self::assertArrayNotHasKey('registryChecksum', $importedManifest->assets);
        self::assertSame($beforeOutbox + 1, DB::table('sys_outbox_events')->where('scope_id', $targetSiteId)->where('event_type', 'publication.released')->count());

        // UUID-shaped handle != documentId is preserved verbatim on target.
        $newHome = $documents->findByHandle($targetCtx, $uuidHandle);
        self::assertNotNull($newHome);
        self::assertNotSame($homeId, $newHome['documentId']);
        // Also confirm the freshly imported page has no draft yet (only sealed revision 1).
        self::assertSame(0, DB::table('cms_drafts')->where('site_id', $targetSiteId)->where('document_id', $newHome['documentId'])->count());
    }

    public function test_import_rejects_mismatched_envelope_node_id(): void
    {
        $owner = $this->createStaff();
        $sourceSiteId = $this->siteId;
        $targetSiteId = $this->createSite('mismatch-target');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $sourceSiteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $targetSiteId);

        $archivePath = $this->seedAndExportSourceSite($sourceSiteId, $owner);
        $tamperedPath = $this->tmpDir.'/tampered-nodeid.zip';
        copy($archivePath, $tamperedPath);

        $zip = new ZipArchive;
        self::assertTrue($zip->open($tamperedPath) === true);
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        /** @var list<array<string, mixed>> $revs */
        $revs = json_decode((string) $zip->getFromName('revisions/data.json'), true, flags: JSON_THROW_ON_ERROR);
        $otherDocId = (string) $revs[1]['documentId'];
        $revs[0]['document']['nodeId'] = $otherDocId;
        $newRevsJson = BundleManifestV2::canonicalJson($revs);
        $zip->addFromString('revisions/data.json', $newRevsJson);
        $digests = $manifest['sectionDigests'];
        $digests['revisions'] = hash('sha256', $newRevsJson);
        $newManifest = BundleManifestV2::create(
            sourceInstallationId: (string) $manifest['sourceInstallationId'],
            sourceSiteId: (string) $manifest['sourceSiteId'],
            sectionDigests: $digests,
            exportedAt: (string) $manifest['exportedAt'],
            idRemappingRequired: (bool) $manifest['idRemappingRequired'],
            verifyReferenceMultiset: (bool) $manifest['verifyReferenceMultiset'],
        );
        $zip->addFromString('manifest.json', $newManifest->toJson());
        $zip->close();

        $this->enterSite($targetSiteId);
        try {
            $this->app->make(SiteBundleImporter::class)->importFromArchive(
                $this->app->make(ExecutionContext::class),
                $owner,
                $tamperedPath,
                approvedDigest: $newManifest->bundleDigest,
            );
            self::fail('Expected mismatched envelope nodeId to be rejected.');
        } catch (\Throwable) {
            self::assertSame(0, DB::table('cms_revisions')->where('site_id', $targetSiteId)->count());
        }
    }

    private function makeJpeg(): string
    {
        $img = imagecreatetruecolor(64, 64);
        self::assertNotFalse($img);
        ob_start();
        imagejpeg($img, null, 85);

        return (string) ob_get_clean();
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
