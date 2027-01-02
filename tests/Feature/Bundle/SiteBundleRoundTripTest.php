<?php

declare(strict_types=1);

namespace Tests\Feature\Bundle;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\StaffPrincipal;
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
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceEntry;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\SaveDraft;
use Flex\Content\SealRevision;
use Flex\Dam\Dam\SqlAssetManager;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Dam\Processing\GdDriver;
use Flex\Dam\Security\SvgSanitizer;
use Flex\Dam\Security\UploadSecurityInspector;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\RouteEntry;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Redirects\RedirectRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Database\WriteScope;
use Vaulter\Media\Cas\BlobLock;
use Vaulter\Media\Cas\BlobPinStore;
use Vaulter\Media\Cas\BlobStore;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Repositories\Cas\BlobStoreRepository;
use Vaulter\Schema\IdStrategyResolver;
use ZipArchive;

/**
 * Verifies graph SiteBundle v2 export from s1 -> import into clean s2:
 * - all UUIDv7s remapped and disjoint from source IDs;
 * - cms_references multiset matches (including duplicate section refs & file refs);
 * - cms_med_placements and pub_routes rebuilt cleanly;
 * - tampered section digest fails closed before any DB write.
 */
final class SiteBundleRoundTripTest extends TestCase
{
    public const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    private const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    private const string SITE_S1 = '01950000-0000-7000-8000-000000000100';

    private const string SITE_S2 = '01950000-0000-7000-8000-000000000200';

    public const string ACTOR_ID = '01950000-0000-7000-8000-000000000099';

    private string $schema = '';

    private string $tmpDir = '';

    private ?Connection $conn = null;

    private ?SqlAssetManager $assetManager = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p11_bundle_'.bin2hex(random_bytes(4));
        $this->tmpDir = sys_get_temp_dir().'/flexcms_p11_bundle_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir.'/storage', 0700, true);

        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $app->singleton('config', fn (): Repository => new Repository([
            'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => TestEnvironment::pgConnectionConfig('app')]],
            'filesystems' => [
                'default' => 'local',
                'disks' => ['local' => ['driver' => 'local', 'root' => $this->tmpDir.'/storage', 'throw' => false]],
            ],
            'vaulter' => ['database' => ['connection' => 'pgsql', 'prefix' => 'v_']],
            'vaulter-media' => ['disk' => 'local', 'dedup' => ['scope' => 'tenant'], 'gc' => ['grace_hours' => 0, 'orphan_grace_hours' => 0]],
        ]));

        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance(\Illuminate\Contracts\Events\Dispatcher::class, $events);
        $app->singleton('filesystem', static fn (Application $a): FilesystemManager => new FilesystemManager($a));
        $app->singleton(Factory::class, static fn (Application $a): FilesystemManager => $a->make('filesystem'));

        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->getDatabaseManager()->setDefaultConnection('pgsql');
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        Model::clearBootedModels();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection('pgsql')->getSchemaBuilder());
        $app->instance('db.connection', $capsule->getConnection('pgsql'));

        $conn = $capsule->getConnection('pgsql');
        self::assertInstanceOf(Connection::class, $conn);
        $this->conn = $conn;
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, public, pg_temp");

        $this->assetManager = $this->buildAssetManager($app, $conn);

        foreach ([
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010040_create_sys_settings.php',
            $root.'/core/foundation/database/migrations/tenant/2026_12_30_010045_harden_sys_settings.php',
            $root.'/extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000101_create_v_blobs_table.php',
            $root.'/extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000102_create_v_blob_references_table.php',
            $root.'/extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000103_add_wrapped_dek_to_v_blobs_table.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100010_create_med_files.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100020_create_med_relations.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100030_create_med_operations.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100040_create_med_conversions.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100995_add_lookup_indexes.php',
            $root.'/core/dam/database/migrations/tenant/2026_12_30_100100_create_med_dam_tables.php',
            $root.'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php',
            $root.'/packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php',
            $root.'/packages/media/database/migrations/2026_12_30_000100_create_cms_med_tables.php',
            $root.'/packages/publication/database/migrations/tenant/2026_12_30_000200_create_pub_release_tables.php',
            $root.'/packages/forms/database/migrations/2026_12_30_000400_create_frm_tables.php',
            $root.'/packages/bundle/database/migrations/2026_12_31_000200_create_bnd_tables.php',
        ] as $migPath) {
            $mig = require $migPath;
            self::assertIsObject($mig);
            self::assertTrue(method_exists($mig, 'up'));
            $mig->up();
        }

        // Seed s1 and clean s2 sites
        $now = '2026-12-30T00:00:00+00:00';
        foreach ([
            [self::SITE_S1, 'site-one', 'Site One'],
            [self::SITE_S2, 'site-two', 'Site Two'],
        ] as [$siteId, $handle, $title]) {
            $conn->table('site_sites')->insert([
                'installation_id' => self::INSTALL_ID,
                'site_id' => $siteId,
                'account_id' => 'acc-p11',
                'handle' => $handle,
                'title' => $title,
                'default_locale' => 'ru',
                'enabled_locales' => json_encode(['ru'], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection && $this->schema !== '') {
            try {
                $this->conn->statement('RESET search_path');
                $this->conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
                $this->conn->disconnect();
            } catch (\Throwable) {
                // Best-effort schema cleanup.
            }
        }
        $this->removeDir($this->tmpDir);
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_site_bundle_v2_round_trip_remaps_uuids_and_preserves_reference_multiset(): void
    {
        $conn = $this->conn ?? throw new \LogicException;
        $assets = $this->assetManager ?? throw new \LogicException;
        $s1 = $this->ctx(self::SITE_S1);
        $s2 = $this->ctx(self::SITE_S2);
        $actor = $this->actor();

        $jobs = new BundleJobRepository($conn);
        $blueprints = new BlueprintRepository($conn);
        $compileType = new CompileType;
        $documents = new DocumentManager($conn);
        $allowAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        $saveDraft = SaveDraft::forConnection($conn, $allowAll);
        $sealRevision = SealRevision::forConnection($conn, $allowAll);
        $placements = new PlacementRepository($conn);
        $releases = new ReleaseRows($conn);
        $redirects = new RedirectRepository($conn);
        $forms = new FormsRepository($conn);
        $settings = new CascadeSettingsStore($conn);

        // Seed Blueprint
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

        // Seed media asset in s1
        $jpeg = $this->makeJpeg();
        $uploaded = $assets->upload($s1, new AssetUpload(
            requestKey: 's1-hero',
            originalName: 'hero.jpg',
            bytes: $jpeg,
            declaredMimeType: 'image/jpeg',
            kind: 'image',
            visibility: AssetVisibility::Public,
            altDefault: 'Hero',
            title: 'Hero image',
            uploadedBy: self::ACTOR_ID,
        ));

        // Seed 3 documents: parent home, shared section weekly, child delivery (2 dup section refs + 1 file ref)
        $homeId = (string) Str::uuid7();
        $weeklyId = (string) Str::uuid7();
        $deliveryId = (string) Str::uuid7();

        $documents->create($s1, 'home', NodeKind::Page, 'ru', 'home', 'Главная', documentId: $homeId, status: 'published');
        $documents->create($s1, 'weekly', NodeKind::Section, 'ru', 'weekly', 'Недельный блок', documentId: $weeklyId, status: 'published');
        $documents->create($s1, 'delivery', NodeKind::Page, 'ru', 'delivery', 'Доставка', blueprintKey: 'article', parentId: $homeId, documentId: $deliveryId, status: 'published');

        $first = $saveDraft->saveDocument($s1, new DocumentDraftPatch($homeId, 'ru', 0, 's1-home-first', [
            'format' => 1, 'schemaVersion' => 1, 'slug' => 'home', 'slots' => [], 'seo' => ['title' => 'withdrawn'],
        ]), $actor);
        $sealRevision->sealDocument($s1, new RevisionRequest($homeId, 'ru', $first->version), $actor);
        $dHome = $saveDraft->saveDocument($s1, new DocumentDraftPatch($homeId, 'ru', $first->version, 's1-home', [], ['seo']), $actor);
        $rHome = $sealRevision->sealDocument($s1, new RevisionRequest($homeId, 'ru', $dHome->version), $actor);

        $dWeekly = $saveDraft->saveDocument($s1, new DocumentDraftPatch($weeklyId, 'ru', 0, 's1-weekly', ['format' => 1, 'schemaVersion' => 1, 'slug' => 'weekly', 'slots' => []]), $actor);
        $rWeekly = $sealRevision->sealDocument($s1, new RevisionRequest($weeklyId, 'ru', $dWeekly->version), $actor);

        $dDelivery = $saveDraft->saveDocument($s1, new DocumentDraftPatch($deliveryId, 'ru', 0, 's1-delivery', [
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
        ]), $actor);
        $rDelivery = $sealRevision->sealDocument($s1, new RevisionRequest($deliveryId, 'ru', $dDelivery->version), $actor);
        self::assertSame(3, $rDelivery['referenceCount']);

        // Record placement & confirm published
        $placementId = $placements->recordPlacement($s1, $uploaded->id, 1, 'cms.page', $deliveryId, 'img-1', AssetVisibility::Public, markPublished: true);

        // Publish release #1 in s1 with canonical routes + 301 redirect
        $routeEntries = [
            new RouteEntry(self::SITE_S1, 'ru', 1, '/', 'cms.content', $homeId, 'canonical', true, 1),
            new RouteEntry(self::SITE_S1, 'ru', 1, '/delivery', 'cms.content', $deliveryId, 'canonical', true, 1),
            new RouteEntry(self::SITE_S1, 'ru', 1, '/old-delivery', 'cms.content', $deliveryId, 'redirect', false, 1),
        ];
        $routeMap = new RouteMap($routeEntries, ['/' => 'ru', '/delivery' => 'ru', '/old-delivery' => 'ru'], 's1.test', [], [], [], str_repeat('1', 64));
        $manifestS1 = Manifest::create(
            self::INSTALL_ID,
            self::SITE_S1,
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
        $releases->insertRelease($s1, $manifestS1, 's1-r1', str_repeat('a', 64), self::ACTOR_ID, str_repeat('b', 64), (string) Str::uuid7(), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $releases->insertRoutes($s1, 1, $routeMap);
        $conn->statement('SET CONSTRAINTS ALL IMMEDIATE');
        self::assertTrue($releases->advance($s1, new ExpectedHead(null), $manifestS1));

        // Seed redirect, form, and site settings
        $redirects->upsert($s1, '/legacy-url', '/delivery', 301, true, 'ru');
        $formS1 = $forms->createForm($s1, 'contact', 'Обратная связь', ['fields' => ['email']], 90);
        $settings->put('site', self::TENANT_ID, self::SITE_S1, 'brand', 'title', 'Site One', isSecret: false, publicSafe: true, autoload: true);
        $settings->put('site', self::TENANT_ID, self::SITE_S1, 'brand', 'secret_token', 'do-not-export', isSecret: true, publicSafe: false, autoload: false);

        // Export s1 to SiteBundle v2 archive
        $archivePath = $this->tmpDir.'/s1-bundle.zip';
        $exporter = new SiteBundleExporter($conn, $jobs, $blueprints, $sealRevision, $assets, $placements, $releases, $redirects, $forms);
        $exportRes = $exporter->exportToArchive($s1, $archivePath);

        self::assertSame(BundleManifestV2::BUNDLE_VERSION, $exportRes['manifest']->bundleVersion);
        self::assertSame(BundleManifestV2::SECTIONS, $exportRes['manifest']->sections);
        self::assertFileExists($archivePath);
        self::assertSame('completed', $jobs->findJob($exportRes['jobId'])?->status);
        self::assertCount(count(BundleManifestV2::SECTIONS), $jobs->listCursors($exportRes['jobId']));

        // Import into clean s2
        $contexts = new ContextStateHolder;
        $contexts->bind($s2);
        $importer = new SiteBundleImporter($jobs, $blueprints, $compileType, $documents, $saveDraft, $sealRevision, $assets, $placements, $releases, $redirects, $forms, $settings, new BundleAccess($contexts, $allowAll));
        $report = $importer->importFromArchive($s2, $actor, $archivePath, approvedDigest: $exportRes['manifest']->bundleDigest);

        self::assertTrue($report->referenceMultisetVerified);
        self::assertSame(1, $report->blueprintsImported);
        self::assertSame(1, $report->mediaFilesImported);
        self::assertSame(3, $report->documentsImported);
        self::assertSame(4, $report->revisionsImported);
        self::assertSame(1, $report->placementsImported);
        self::assertSame(1, $report->formsImported);
        self::assertSame(1, $report->redirectsImported);
        self::assertSame(1, $report->settingsImported, 'Secret setting must not be exported/imported.');
        self::assertSame(1, $report->releaseNo);
        $importJob = $jobs->findJob($report->jobId);
        self::assertNotNull($importJob);
        self::assertSame('completed', $importJob->status);
        self::assertSame('import', $importJob->direction);
        self::assertCount(count(BundleManifestV2::SECTIONS) + 1, $jobs->listCursors($report->jobId));
        self::assertSame('private-media-v1', $jobs->findCursor($report->jobId, 'policy')?->cursorKey);
        self::assertArrayNotHasKey('checkpoint', $importJob->report ?? []);

        // Verify ALL UUIDv7s are remapped and disjoint from s1
        $newHomeId = $report->documentIdMap[$homeId];
        $published = $conn->table('cms_revisions')->where('site_id', self::SITE_S2)
            ->where('document_id', $newHomeId)->where('revision', 2)->value('document');
        self::assertIsString($published);
        self::assertStringNotContainsString('withdrawn', $published);
        $newWeeklyId = $report->documentIdMap[$weeklyId];
        $newDeliveryId = $report->documentIdMap[$deliveryId];
        $newFileId = $report->fileIdMap[$uploaded->id];
        $newFormId = $report->formIdMap[$formS1->id];

        foreach ([$newHomeId, $newWeeklyId, $newDeliveryId, $newFileId, $newFormId] as $id) {
            self::assertTrue(Str::isUuid($id, 7), "Expected UUIDv7, got {$id}");
        }
        self::assertNotSame($homeId, $newHomeId);
        self::assertNotSame($weeklyId, $newWeeklyId);
        self::assertNotSame($deliveryId, $newDeliveryId);
        self::assertNotSame($uploaded->id, $newFileId);
        self::assertNotSame($formS1->id, $newFormId);

        // Verify parent hierarchy & reference multiset in s2
        $s2Delivery = $documents->findById($s2, $newDeliveryId);
        self::assertNotNull($s2Delivery);
        self::assertSame($newHomeId, $s2Delivery['parentId']);

        $s2Refs = $sealRevision->readReferences($s2, $newDeliveryId, 'ru', 1);
        self::assertSame(3, $s2Refs->count());
        $targets = array_map(static fn (ReferenceEntry $e): string => "{$e->kind}:{$e->target}", $s2Refs->entries);
        sort($targets);
        self::assertSame([
            "file:{$newFileId}",
            "section:{$newWeeklyId}",
            "section:{$newWeeklyId}",
        ], $targets);

        // Verify placements & routes in s2
        $s2Placements = $placements->listForFile($s2, $newFileId);
        self::assertCount(1, $s2Placements);
        self::assertSame($newDeliveryId, $s2Placements[0]->owner_id);
        self::assertNull($s2Placements[0]->first_published_at);
        self::assertSame('private', $s2Placements[0]->visibility);
        self::assertSame(AssetVisibility::Private, $assets->find($s2, $newFileId)?->visibility);

        $resolved = $releases->resolveRoute($s2, 'ru', '/delivery', 1);
        self::assertNotNull($resolved);
        self::assertSame($newDeliveryId, $resolved['target']);
        self::assertSame('canonical', $resolved['kind']);

        $resolvedRedir = $releases->resolveRoute($s2, 'ru', '/old-delivery', 1);
        self::assertNotNull($resolvedRedir);
        self::assertSame($newDeliveryId, $resolvedRedir['target']);
        self::assertSame('redirect', $resolvedRedir['kind']);

        // Verify blueprint, redirect, form, and non-secret setting
        self::assertNotNull($blueprints->find($s2, 'article'));
        self::assertNotNull($redirects->findActive($s2, '/legacy-url', 'ru'));
        self::assertNotNull($forms->findFormByHandle($s2, 'contact'));
        self::assertSame('Site One', $settings->get('brand', 'title', self::TENANT_ID, self::SITE_S2));
        self::assertNull($settings->get('brand', 'secret_token', self::TENANT_ID, self::SITE_S2));

        // Negative control: tampered section JSON fails closed BEFORE any DB write!
        $tamperedZip = $this->tmpDir.'/tampered.zip';
        copy($archivePath, $tamperedZip);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($tamperedZip) === true);
        $zip->addFromString('forms/data.json', '[] ');
        $zip->close();

        $siteS3 = '01950000-0000-7000-8000-000000000300';
        $conn->table('site_sites')->insert([
            'installation_id' => self::INSTALL_ID,
            'site_id' => $siteS3,
            'account_id' => 'acc-p11',
            'handle' => 'site-three',
            'title' => 'Site Three',
            'default_locale' => 'ru',
            'enabled_locales' => json_encode(['ru'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'version' => 1,
            'created_at' => '2026-12-30T00:00:00+00:00',
            'updated_at' => '2026-12-30T00:00:00+00:00',
        ]);
        $s3 = $this->ctx($siteS3);

        try {
            $contexts->bind($s3);
            $importer->importFromArchive($s3, $actor, $tamperedZip);
            self::fail('Expected section_digest_mismatch on tampered archive.');
        } catch (BundleException $e) {
            self::assertSame('section_digest_mismatch', $e->errorCode);
        }
        self::assertSame(0, $conn->table('cms_documents')->where('site_id', $siteS3)->count());
    }

    private function ctx(string $siteId): ExecutionContext
    {
        return new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', $siteId),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    private function actor(): Principal
    {
        return new class implements StaffPrincipal
        {
            public function mayAct(): bool
            {
                return true;
            }

            public function belongsToInstallation(string $installationId): bool
            {
                return $installationId === SiteBundleRoundTripTest::INSTALL_ID;
            }

            public function principalId(): string
            {
                return SiteBundleRoundTripTest::ACTOR_ID;
            }

            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }

            public function authVersion(): int
            {
                return 1;
            }
        };
    }

    private function buildAssetManager(Application $app, Connection $conn): SqlAssetManager
    {
        $dbOptions = new DatabaseOptions(connection: 'pgsql', tablePrefix: 'v_');
        $app->instance(DatabaseOptions::class, $dbOptions);
        $app->instance(WriteScope::class, new WriteScope($dbOptions));
        $vaulterDb = new VaulterDatabase($dbOptions, $app->make('db'), $app);
        $app->instance(VaulterDatabase::class, $vaulterDb);
        $mediaOptions = MediaOptions::fromArray(['disk' => 'local', 'dedup' => ['scope' => 'tenant'], 'gc' => ['grace_hours' => 0, 'orphan_grace_hours' => 0]], 'vaulter-media');
        $metrics = new class implements MetricsRecorder
        {
            public function counter(string $name, int|float $amount = 1, array $labels = []): void {}

            public function gauge(string $name, int|float $value, array $labels = []): void {}

            public function histogram(string $name, int|float $value, array $labels = []): void {}

            public function timing(string $name, callable $operation, array $labels = []): mixed
            {
                return $operation();
            }
        };
        $app->instance(MetricsRecorder::class, $metrics);
        $storageDriver = new FlysystemStorageDriver($mediaOptions);
        $contentStore = new Sha256ContentStore($storageDriver, static fn (): null => null);
        $blobLock = new BlobLock($vaulterDb);
        $blobRepo = new BlobStoreRepository($mediaOptions, $blobLock, $vaulterDb);
        $idStrategy = new IdStrategyResolver(IdsOptions::fromArray([]));
        $pinStore = new BlobPinStore($vaulterDb, $blobLock, $blobRepo, $contentStore, $dbOptions, $idStrategy, $mediaOptions);
        $blobStore = new BlobStore($contentStore, $blobLock, $blobRepo, $vaulterDb, $mediaOptions, static fn (): null => null);
        $clock = new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-30T00:00:00Z', new DateTimeZone('UTC'));
            }
        };

        return new SqlAssetManager($conn, $vaulterDb, $blobStore, $pinStore, new UploadSecurityInspector, new SvgSanitizer, new GdDriver, $clock);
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
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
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
