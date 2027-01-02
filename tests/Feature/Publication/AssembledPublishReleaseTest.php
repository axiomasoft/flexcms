<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Access\Contracts\AccessChecker;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Bundle\SiteBundle\PageDraftTransfer;
use Flex\Bundle\SiteBundle\SiteBundleExporter;
use Flex\Bundle\SiteBundle\SiteBundleImporter;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\CreateMenu;
use Flex\Content\CreatePage;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\EffectiveValues;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\StrictJsonDecoder;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Operations\ListPagesOperation;
use Flex\Content\PageWorkspace;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Exceptions\MediaNotFoundException;
use Flex\Dam\Exceptions\MediaRevokedException;
use Flex\Dam\Revocation\RevokeAsset;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Messaging\EventOutbox;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduler;
use Flex\Foundation\Scheduling\Data\ScheduleResult;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Publication\ConfirmPlacements;
use Flex\Media\Publication\ImageLocation;
use Flex\Media\Publication\PreparedPlacement;
use Flex\Media\Publication\PreparePagePlacements;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\CompareImpact;
use Flex\Publication\Contracts\PublishReleaseObserver;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Contracts\SnapshotVerifier;
use Flex\Publication\Data\ApprovalConsumption;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\RouteContribution;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Operations\AuditSeoOperation;
use Flex\Publication\Operations\InspectReleaseImpactOperation;
use Flex\Publication\Operations\PublishReleaseToolOperation;
use Flex\Publication\Operations\RequestReleaseApprovalOperation;
use Flex\Publication\PrepareRelease;
use Flex\Publication\PublicationManager;
use Flex\Publication\PublishRelease;
use Flex\Publication\Queries\ResolvePage;
use Flex\Publication\Scheduling\ScheduledReleaseHandler;
use Flex\Publication\Scheduling\ScheduledReleasePlanner;
use Flex\Render\Data\BlockRegistry;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\CompilesCmsBlocks;
use Tests\Support\SeedDocuments;
use Tests\Support\TestEnvironment;

/**
 * End-to-end assembled-app tests for the unified PublishRelease::handle() path
 * over real PostgreSQL 17 (app + control clusters), real AzGuard grants, real
 * QueuedAuditLogger, real compiled block release, and zero container doubles.
 */
final class AssembledPublishReleaseTest extends AssembledAppTestCase
{
    use CompilesCmsBlocks;

    private const string EPOCH = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $directory = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_pub_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->directory = sys_get_temp_dir().'/flex-pub-assembled-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);

        DB::table('site_sites')->where('site_id', $this->siteId)->update([
            'account_id' => $this->installationId,
        ]);

        $ctrlDbConfig = TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', ['search_path' => $this->controlSchema] + $ctrlDbConfig);

        /** @var object{cluster: string, db: string} $appIdentity */
        $appIdentity = DB::connection('pgsql')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');
        /** @var object{cluster: string, db: string} $ctrlIdentity */
        $ctrlIdentity = DB::connection('control')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');

        $topologyFile = $this->directory.'/topology.json';
        file_put_contents($topologyFile, json_encode([
            'deployment' => $this->deploymentId,
            'installation' => $this->installationId,
            'appDatabase' => $appIdentity->db,
            'appCluster' => $appIdentity->cluster,
            'appRecovery' => 'app-recovery-1',
            'controlDatabase' => $ctrlIdentity->db,
            'controlCluster' => $ctrlIdentity->cluster,
            'controlRecovery' => 'control-recovery-1',
        ], JSON_THROW_ON_ERROR));
        chmod($topologyFile, 0600);

        $this->app['config']->set('flex.scope.deployment_id', $this->deploymentId);
        $this->app['config']->set('flex.scope.control_connection', 'control');
        $this->app['config']->set('flex-operations.schema.tenant.database', $appIdentity->db);
        $this->app['config']->set('flex-operations.schema.budget.database', $ctrlIdentity->db);
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $topologyFile);
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: self::EPOCH));
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

        DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());

        foreach ([
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010050_create_sys_audit_log.php',
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        $this->app->make(DatabaseScopeControl::class)->register(
            $this->installationId,
            new PhysicalBinding(
                deploymentId: $this->deploymentId,
                bindingId: (string) Str::uuid7(),
                bindingGeneration: 1,
                accountIncarnation: (string) Str::uuid7(),
                restoreEpoch: self::EPOCH,
                mode: 'open',
                controlRevision: 1,
            ),
        );

        $this->compileCmsBlocks($this->directory);

        $this->bindSiteHost($this->siteId, 'main.example.test');
        $this->enterSite($this->siteId);
    }

    private function bindSiteHost(string $site, string $host): void
    {
        DB::table('site_bindings')->insert([
            'installation_id' => $this->installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $site,
            'host' => $host,
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->directory !== '') {
            (new Filesystem)->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_sealed_revision_lookup_is_one_scoped_read_by_handle_or_uuid(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $node = $this->createPageWithHeading($scope, $this->grantPublisherStaff(), 'guide', 'Страница', 'read-page');
        $id = DB::table('cms_documents')->where('handle', $node)->value('document_id');
        self::assertIsString($id);
        $documents = $this->app->make(DocumentRepository::class);

        DB::enableQueryLog();
        try {
            $byHandle = $documents->read($scope, new RevisionKey(new DocumentKey($scope, $node, 'ru'), 1));
            $byId = $documents->read($scope, new RevisionKey(new DocumentKey($scope, $id, 'ru'), 1));
            self::assertSame($byHandle->documentHash, $byId->documentHash);
            self::assertCount(2, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $otherSite = ExecutionContext::fromScalarProjection(['scopeId' => (string) Str::uuid7()] + $scope->toScalarProjection());
        $otherInstall = ExecutionContext::fromScalarProjection(['installationId' => (string) Str::uuid7()] + $scope->toScalarProjection());
        // Reusing a UUID is legal across scopes. The local node exists but only the
        // original scope owns a revision, so both join predicates matter.
        $manager = new DocumentManager(DB::connection());
        foreach ([$otherSite, $otherInstall] as $foreign) {
            $manager->create($foreign, new NewDocument(handle: 'unpublished', kind: NodeKind::Page, locale: 'ru', slug: 'guide', title: 'Черновик', documentId: $id));
        }

        foreach ([
            [$otherSite, $node, 'ru', 1, 'Node'],
            [$otherInstall, $node, 'ru', 1, 'Node'],
            [$otherSite, $id, 'ru', 1, 'Revision'],
            [$otherInstall, $id, 'ru', 1, 'Revision'],
            [$scope, $node, 'en', 1, 'Revision'],
            [$scope, $node, 'ru', 2, 'Revision'],
        ] as [$context, $target, $locale, $number, $missing]) {
            $key = new RevisionKey(new DocumentKey($context, $target, $locale), $number);
            try {
                $documents->read($context, $key);
                self::fail('A foreign document or absent revision must stay hidden.');
            } catch (ContentException $error) {
                self::assertSame('hidden', $error->errorCode);
                self::assertSame(404, $error->httpStatus);
                self::assertStringStartsWith($missing, $error->getMessage());
            }
        }
    }

    public function test_a_contributed_route_cannot_hide_a_shared_menu_from_cold_or_warm_reads(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $siteScope = AssignmentScopeRef::of('site', $this->siteId);
        $grants->grantPermission('cms.document.read', on: $siteScope);
        $grants->grantPermission('cms.document.preview', on: $siteScope);
        $page = $this->createPageWithHeading($scope, $staff, 'first', 'Страница', 'menu-page');
        $menu = $this->app->make(CreateMenu::class)->handle($scope, $staff, 'ru');
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $menu, 'ru', 1, 'r1', 'menu-items', [[
                'op' => 'set_menu_items', 'items' => [['label' => 'Ссылка', 'targetNodeId' => $page]],
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($menu, 'ru', $draft->version));
        $changes = new ChangeSet(
            null,
            [$page => ['ru' => 1], $menu => ['ru' => 1]],
            release: 'r1',
            routeContributions: [new RouteContribution('ru', '/navigation', 'cms.content', $menu)],
            canonicalDomain: 'main.example.test',
        );
        $candidate = $this->app->make(PrepareRelease::class)->handle($scope, $staff, $changes, 'menu-session');
        self::assertSame([$menu], $candidate->manifest->sharedDocumentIds);
        $this->app->make(PublishRelease::class)->handle($scope, $staff, PublishInput::fromCandidate($candidate, 'menu-publish'));
        $this->app['auth']->forgetGuards();
        $pages = $this->app->make(ResolvePage::class);
        $cold = $pages->handle($scope, null, new PageRequest('/first', 'main.example.test'));
        self::assertFalse($cold->cacheHit);
        self::assertSame('/first', $cold->menu[0]['href']);
        self::assertCount(1, $pages->warm($scope, $candidate->manifest));
        $warm = $pages->handle($scope, null, new PageRequest('/first', 'main.example.test', 'html'));
        self::assertTrue($warm->cacheHit);
        self::assertSame($cold->menu, $warm->menu);
    }

    public function test_impact_recheck_reads_sealed_revisions_in_two_batches_inside_publication(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $manager = $this->app->make(PublicationManager::class);
        $first = $this->createPageWithHeading($scope, $staff, 'first', 'Версия 1', 'first');
        $other = $this->createPageWithHeading($scope, $staff, 'other', 'Без изменений', 'other');
        $manager->publishChanges($scope, $staff, new ChangeSet(
            null, [$first => ['ru' => 1], $other => ['ru' => 1]], release: 'r1', canonicalDomain: 'main.example.test',
        ), 'first');
        $this->updateAndSealHeading($scope, $staff, $first, 2, 'Версия 2', 'update');
        $candidate = $manager->prepare($scope, $staff, new ChangeSet(1, [$first => ['ru' => 2]], release: 'r1'), 'update');

        DB::enableQueryLog();
        try {
            $receipt = $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'update'));
            $reads = 0;
            foreach (DB::getQueryLog() as $query) {
                // Publication guards can read revisions separately during the head switch.
                if (str_starts_with($query['query'], 'INSERT INTO pub_releases')) {
                    break;
                }
                if (str_contains($query['query'], 'cms_revisions')) {
                    $reads++;
                }
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        self::assertSame(2, $reads, 'One batch for the active release and one for the changed revision.');
        self::assertSame(2, $receipt->releaseNo);
        self::assertSame($candidate->manifest->manifestHash, $receipt->manifestHash);
        self::assertSame($candidate->manifest->documents, $manager->loadManifest($scope)?->documents);
    }

    public function test_rechecks_publication_right_for_page_affected_only_through_a_shared_section(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $grants->grantPermission('cms.document.read', on: AssignmentScopeRef::of('site', $this->siteId));
        $manager = $this->app->make(PublicationManager::class);
        $save = $this->app->make(SaveDraft::class);
        $seal = $this->app->make(SealRevision::class);

        $section = 'shared';
        (new DocumentManager(DB::connection()))->create($scope, new NewDocument(handle: $section, kind: NodeKind::Section, locale: 'ru', slug: 'shared', title: 'Shared'));
        $values = ['heading' => 'First', 'text' => 'Body'];
        $initial = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($scope, $section, 'ru'), 0, null, new SectionBody($values));
        $draft = $save->handle($scope, $staff, new DraftPatch($section, 'ru', 0, 'r1', 'section', []), $initial);
        $seal->handle($scope, $staff, new SealRequest($section, 'ru', $draft->version));

        $page = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => 'page-create', 'slug' => 'home', 'title' => 'Home', 'index' => true,
        ]);
        $draft = $save->handle($scope, $staff, new DraftPatch($page, 'ru', 1, 'r1', 'page', [[
            'op' => 'add', 'slot' => 'main', 'instance' => 'welcome', 'type' => 'core.text-media',
            'variant' => 'default', 'preset' => $section, 'overrides' => ['text' => 'Body'],
        ]]));
        $seal->handle($scope, $staff, new SealRequest($page, 'ru', $draft->version), new EffectiveValues(sharedSections: [$section => $values]));
        $manager->publishChanges($scope, $staff, new ChangeSet(
            null, [$page => ['ru' => 1], $section => ['ru' => 1]], release: 'r1', canonicalDomain: 'main.example.test',
        ), 'initial');
        $draft = $save->handle($scope, $staff, new DraftPatch($section, 'ru', 1, 'r1', 'section-update', [[
            'op' => 'set_section_field', 'fieldId' => 'heading', 'value' => 'Second',
        ]]));
        $seal->handle($scope, $staff, new SealRequest($section, 'ru', $draft->version));
        $candidate = $manager->prepare($scope, $staff, new ChangeSet(1, [$section => ['ru' => 2]], release: 'r1'), 'update');
        self::assertSame([$page], array_column($candidate->impact->affectedPages, 'nodeId'));

        // A stale cache summary cannot narrow the scope of the transaction-time checks.
        $store = $this->app->make(CandidateStore::class);
        $cached = $candidate->toCacheArray();
        $cached['impact']['affectedPages'] = [];
        $store->put(ReleaseCandidate::fromCacheArray($cached));

        $sectionOnly = new class implements AccessChecker
        {
            /** @var list<string> */
            public array $checked = [];

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                if (! $record instanceof Revision) {
                    return false;
                }
                $this->checked[] = $record->key->sourceKey($record->kind);

                return $record->kind === NodeKind::Section;
            }
        };
        $publisher = new PublishRelease(
            releases: $this->app->make(ReleaseRepository::class),
            authorizer: new PublicationAuthorizer($sectionOnly),
            documentRows: $this->app->make(DocumentRepository::class),
            compareImpact: $this->app->make(CompareImpact::class),
            candidates: $store,
            events: $this->app->make(EventOutbox::class),
            preparer: $this->app->make(PrepareRelease::class),
        );
        $withdraw = $manager->prepare($scope, $staff, new ChangeSet(
            1, [], release: 'r1', withdrawals: [$page => ['ru' => 1]],
        ), 'remove');
        $this->updateAndSealHeading($scope, $staff, $page, 2, 'Local heading', 'local');
        $replace = $manager->prepare($scope, $staff, new ChangeSet(1, [$page => ['ru' => 2]], release: 'r1'), 'replace');
        $outbox = DB::table('sys_outbox_events')->count();

        foreach ([
            [$candidate, ['shared/w2', $page.'/r1']],
            [$withdraw, [$page.'/r1']],
            [$replace, [$page.'/r2']],
        ] as [$pending, $expectedChecks]) {
            $sectionOnly->checked = [];
            try {
                $publisher->handle($scope, $staff, PublishInput::fromCandidate($pending, 'section-only'));
                self::fail('Changing or withdrawing the page requires its publication right.');
            } catch (PublicationException $error) {
                self::assertSame('forbidden', $error->errorCode);
                self::assertSame(403, $error->httpStatus);
            }
            self::assertSame($expectedChecks, $sectionOnly->checked);
        }

        self::assertSame(1, $manager->currentHead($scope)->releaseNo);
        self::assertSame(1, DB::table('pub_releases')->count());
        self::assertSame($outbox, DB::table('sys_outbox_events')->count());
        $approved = $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'section-only'));
        self::assertSame(2, $approved->releaseNo);
    }

    public function test_release_queries_do_not_grow_with_the_site(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $counts = [];
        $base = null;
        foreach ([1, 1, 12, 1] as $step => $pages) {
            $revisions = [];
            for ($page = 0; $page < $pages; $page++) {
                $revisions[$this->createPageWithHeading($scope, $staff, "p{$step}-{$page}", 'Страница', "budget-{$step}-{$page}")] = ['ru' => 1];
            }
            $queries = [];
            DB::listen(static function (QueryExecuted $query) use (&$queries): void {
                $queries[] = $query->sql;
            });
            $candidate = $this->app->make(PrepareRelease::class)->handle($scope, $staff, new ChangeSet(
                $base, $revisions, release: 'r1', canonicalDomain: 'main.example.test',
            ));
            $prepared = count($queries);
            $base = $this->app->make(PublishRelease::class)->handle($scope, $staff, PublishInput::fromCandidate($candidate, "budget-{$step}"))->releaseNo;
            $counts[$step] = [$prepared, count($queries) - $prepared];
            self::assertCount(count($candidate->routeMap->entries), DB::table('pub_routes')->where('release_no', $base)->get());
            DB::getEventDispatcher()?->forget(QueryExecuted::class);
        }
        // One unchanged page already needs the full set of batch queries. Thirteen must not add any.
        $report = json_encode($counts, JSON_THROW_ON_ERROR);
        self::assertSame($counts[1], $counts[3], $report);
        // Fixed per-release SQL budget: 20 (CA-20) + 2 live CA-22 site-settings reads (site_sites + site_bindings); publish stays <= 78.
        self::assertLessThanOrEqual(22, $counts[1][0], $report);
        self::assertLessThanOrEqual(78, $counts[1][1], $report);
        // A changed page costs the lock and the insert of its own rows, but no separate permission check.
        self::assertLessThanOrEqual($counts[1][0] + 2 * 11, $counts[2][0], $report);
        self::assertLessThanOrEqual($counts[1][1] + 2 * 11, $counts[2][1], $report);
    }

    public function test_scheduled_and_agent_releases_keep_the_settings_of_the_site(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $releases = $this->app->make(ReleaseRepository::class);
        $keep = $this->createPageWithHeading($scope, $staff, 'keep', 'Остаётся', 'keep');
        $drop = $this->createPageWithHeading($scope, $staff, 'drop', 'Снимается', 'drop');
        $manager = $this->app->make(PublicationManager::class);
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["en", "ru"]']);
        $manager->publishChanges($scope, $staff, new ChangeSet(
            null, [$keep => ['ru' => 1], $drop => ['ru' => 1]], theme: 'showcase', release: 'r1', canonicalDomain: 'main.example.test', supportedLocales: ['ru', 'en'],
        ), 'first');
        $settings = static fn (?Manifest $manifest): array => [$manifest?->theme, $manifest?->release, $manifest?->supportedLocales, $manifest?->canonicalDomain];
        $expected = ['showcase', 'r1', ['en', 'ru'], 'main.example.test'];
        self::assertSame($expected, $settings($manager->loadManifest($scope)));
        $this->get('https://main.example.test/drop')->assertOk();

        $requests = [];
        $scheduler = self::createStub(WakeupScheduler::class);
        $scheduler->method('schedule')->willReturnCallback(static function (WakeupRequest $request) use (&$requests): ScheduleResult {
            $requests[] = $request;

            return new ScheduleResult('created', $request->requestKey, 'wakeup');
        });
        $planner = new ScheduledReleasePlanner($scheduler);
        $data = new DataScope($scope->installationId, $scope->tenantId, $this->siteId, 'b', 1, '1', $scope->restoreEpoch, 'user', $staff->id);
        $run = function (string $key) use (&$requests, $scope): void {
            $this->app->make(ScheduledReleaseHandler::class)->handle(new WakeupDelivery(
                request: array_last($requests) ?? self::fail('Nothing was scheduled.'),
                context: new TenantContext(new AccountRef($scope->tenantId, '1', 'active', [], []), boxed: true),
                generation: 1,
                attempt: 1,
                idempotencyKey: $key,
            ));
        };

        // A job can name the document by its UUID.
        $planner->scheduleUnpublish($scope, $data, (string) DB::table('cms_documents')->where('handle', $drop)->value('document_id'), new \DateTimeImmutable, $staff->id);
        $run('unpublish');
        $manifest = $manager->loadManifest($scope);
        self::assertSame([$keep => ['ru' => 1]], $manifest?->documents);
        self::assertSame($expected, $settings($manifest));
        $this->get('https://main.example.test/drop')->assertNotFound();
        // A repeated delivery finds nothing to withdraw.
        $run('unpublish-again');
        self::assertSame(2, $releases->head($scope)->releaseNo);

        $this->updateAndSealHeading($scope, $staff, $keep, 2, 'Новый заголовок', 'scheduled');
        $planner->schedulePublish($scope, $data, new \DateTimeImmutable, $staff->id, documentId: $keep);
        $run('publish');
        $run('publish');
        $manifest = $manager->loadManifest($scope);
        self::assertSame(3, $manifest?->releaseNo, 'A repeated delivery does not add a release.');
        self::assertSame([$keep => ['ru' => 2]], $manifest->documents);
        self::assertSame($expected, $settings($manifest));

        $this->updateAndSealHeading($scope, $staff, $keep, 3, 'Заголовок агента', 'agent');
        $this->app->make(PublishReleaseToolOperation::class)->handle($scope, $staff);
        self::assertSame($expected, $settings($manager->loadManifest($scope)));
    }

    public function test_a_document_named_by_uuid_or_handle_is_published_once(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);
        $uuid = static fn (string $handle): string => (string) DB::table('cms_documents')->where('handle', $handle)->value('document_id');
        $page = $this->createPageWithHeading($scope, $staff, 'named', 'Первая', 'named');
        $menu = $this->app->make(CreateMenu::class)->handle($scope, $staff, 'ru');
        $version = DB::table('cms_drafts')->where('document_id', $uuid($menu))->value('version');
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($menu, 'ru', is_int($version) ? $version : self::fail('The menu has no draft.')));

        self::assertEquals([$page => ['ru' => 1], $menu => ['ru' => 1]], $this->publishDocuments($scope, $staff, [$uuid($page) => ['ru' => 1], $menu => ['ru' => 1]]));
        $this->updateAndSealHeading($scope, $staff, $page, 2, 'Вторая', 'second');
        self::assertEquals([$page => ['ru' => 2], $menu => ['ru' => 1]], $this->publishDocuments($scope, $staff, [$uuid($page) => ['ru' => 2], strtoupper($uuid($menu)) => ['ru' => 1]]));
        try {
            $this->publishDocuments($scope, $staff, [$uuid($page) => ['ru' => 1], $page => ['ru' => 2]]);
            self::fail('Two revisions of one document were accepted.');
        } catch (PublicationException $error) {
            self::assertSame('duplicate_document', $error->errorCode);
        }
        self::assertSame([$page => ['ru' => 2]], $this->publishDocuments($scope, $staff, [], [$uuid($menu) => ['ru' => 1]]));

        // A release created before this rule can hold a UUID. The next one keeps that name.
        $menuId = $uuid($menu);
        $rename = static fn (string $handle): int => DB::table('cms_documents')->where('document_id', $menuId)->update(['handle' => $handle]);
        $rename($menuId);
        self::assertArrayHasKey($menuId, $this->publishDocuments($scope, $staff, [$menuId => ['ru' => 1]]));
        $rename($menu);
        $this->updateAndSealHeading($scope, $staff, $page, 3, 'Третья', 'third');
        self::assertEquals([$page => ['ru' => 3], $menuId => ['ru' => 1]], $this->publishDocuments($scope, $staff, [$page => ['ru' => 3], $menu => ['ru' => 1]]));
    }

    /**
     * @param  array<string, array<string, int>>  $revisions
     * @param  array<string, array<string, int>>  $withdrawals
     * @return array<string, array<string, int>>
     */
    private function publishDocuments(ExecutionContext $scope, StaffUser $staff, array $revisions, array $withdrawals = []): array
    {
        $manager = $this->app->make(PublicationManager::class);
        $base = $manager->loadManifest($scope)?->releaseNo;
        $manager->publishChanges($scope, $staff, new ChangeSet($base, $revisions, withdrawals: $withdrawals), 'release-'.$base);

        return $manager->loadManifest($scope)->documents ?? [];
    }

    public function test_first_release_takes_its_settings_from_the_site(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPageWithHeading($scope, $staff, 'first', 'Первая', 'first');
        $manager = $this->app->make(PublicationManager::class);
        $changes = new ChangeSet(null, [$page => ['ru' => 1]]);
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["en", "ru"]']);

        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['is_canonical' => false]);
        try {
            $manager->publishChanges($scope, $staff, $changes, 'no-domain');
            self::fail('A release without a canonical domain was published.');
        } catch (PublicationException $error) {
            self::assertSame('canonical_domain_missing', $error->errorCode);
        }
        self::assertSame([], $manager->history($scope));

        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['is_canonical' => true]);
        $manager->publishChanges($scope, $staff, $changes, 'first');
        $manifest = $manager->loadManifest($scope) ?? self::fail('Nothing was published.');
        self::assertSame(['agency', 'r1', ['en', 'ru'], 'main.example.test'], [$manifest->theme, $manifest->release, $manifest->supportedLocales, $manifest->canonicalDomain]);
        $this->get('https://main.example.test/first')->assertOk()->assertSee('https://main.example.test/first', false);
    }

    public function test_page_lists_do_not_query_per_page_and_keep_draft_only_pages(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);
        $documents = $this->app->make(DocumentRepository::class);
        $rows = new SeedDocuments(DB::connection());
        $counts = $sealed = [];
        $list = ['pages' => []];
        foreach ([2, 9] as $step => $pages) {
            for ($page = 0; $page < $pages; $page++) {
                $sealed[] = $this->createPageWithHeading($scope, $staff, "list-{$step}-{$page}", 'Страница', "list-{$step}-{$page}");
            }
            // A numeric handle becomes an integer array key.
            (new DocumentManager(DB::connection()))->create($scope, new NewDocument(handle: "10{$step}", kind: NodeKind::Page, locale: 'ru', slug: "10{$step}", title: 'Draft'));
            $rows->draft($scope, "10{$step}", ['slug' => "10{$step}"]);
            $queries = 0;
            DB::listen(static function () use (&$queries): void {
                $queries++;
            });
            $list = $this->app->make(ListPagesOperation::class)->handle($scope);
            $counts[$step] = [$queries];
            $index = $this->app->make(PageWorkspace::class)->index($scope, $staff);
            $counts[$step][] = $queries - $counts[$step][0];
            DB::getEventDispatcher()?->forget(QueryExecuted::class);
            self::assertCount(count($sealed) + $step + 1, $index);
        }

        self::assertSame($counts[0], $counts[1]);
        self::assertSame(1, $counts[1][0]);
        self::assertSame(['nodeId' => '100', 'locale' => 'ru', 'latestRevision' => 0], $list['pages'][0]);
        self::assertSame([['nodeId' => '100', 'locale' => 'ru', 'latestRevision' => 0]], $this->app->make(ListPagesOperation::class)->handle($scope, 'ru', 1)['pages']);
        self::assertSame([], $this->app->make(ListPagesOperation::class)->handle($scope, 'en')['pages']);
        self::assertEqualsCanonicalizing($sealed, array_keys($documents->latestPageRevisions($scope, sealedOnly: true)));
    }

    public function test_prepare_publish_replay_conflict_and_stale_head(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $nodeId = $this->createPageWithHeading($scope, $staff, 'first', 'Версия 1', 'assembled-p1');

        $prepare = $this->app->make(PrepareRelease::class);
        $publish = $this->app->make(PublishRelease::class);

        $cand1 = $prepare->handle(
            $scope,
            $staff,
            new ChangeSet(null, [$nodeId => ['ru' => 1]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'session-1',
        );
        $receipt1 = $publish->handle($scope, $staff, PublishInput::fromCandidate($cand1, 'op-assembled-1'));
        self::assertSame(1, $receipt1->releaseNo);
        self::assertFalse($receipt1->replayed);

        $this->get('https://main.example.test/first')
            ->assertStatus(200)
            ->assertSee('Версия 1');

        // Exact replay returns same release_no with replayed: true and zero extra rows.
        $replay = $publish->handle($scope, $staff, PublishInput::fromCandidate($cand1, 'op-assembled-1'));
        self::assertSame(1, $replay->releaseNo);
        self::assertTrue($replay->replayed);
        self::assertSame(1, DB::table('pub_releases')->count());

        // Prepare revision 2.
        $this->updateAndSealHeading($scope, $staff, $nodeId, 2, 'Версия 2', 'assembled-p2');
        $cand2 = $prepare->handle(
            $scope,
            $staff,
            new ChangeSet(1, [$nodeId => ['ru' => 2]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'session-1',
        );

        // Reusing operationKey with different input fails with 409 idempotency_conflict.
        try {
            $publish->handle($scope, $staff, PublishInput::fromCandidate($cand2, 'op-assembled-1'));
            self::fail('Expected idempotency_conflict.');
        } catch (PublicationException $e) {
            self::assertSame('idempotency_conflict', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Publish cand2 cleanly, then verify stale candidate prepared against base=1 is rejected with 409 head_changed.
        $candStale = $prepare->handle(
            $scope,
            $staff,
            new ChangeSet(1, [$nodeId => ['ru' => 2]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'session-stale',
        );
        $receipt2 = $publish->handle($scope, $staff, PublishInput::fromCandidate($cand2, 'op-assembled-2'));
        self::assertSame(2, $receipt2->releaseNo);

        try {
            $publish->handle($scope, $staff, PublishInput::fromCandidate($candStale, 'op-assembled-stale'));
            self::fail('Expected head_changed.');
        } catch (PublicationException $e) {
            self::assertSame('head_changed', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
    }

    public function test_rollback_creates_release_3_and_restores_v1_content(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $nodeId = $this->createPageWithHeading($scope, $staff, 'home', 'Начальный заголовок', 'rb-p1');

        $manager = $this->app->make(PublicationManager::class);
        $rel1 = $manager->publishChanges(
            $scope,
            $staff,
            new ChangeSet(null, [$nodeId => ['ru' => 1]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'rb-s1',
            'rb-op-1',
        );
        self::assertSame(1, $rel1->releaseNo);

        $this->updateAndSealHeading($scope, $staff, $nodeId, 2, 'Обновлённый заголовок', 'rb-p2');
        $rel2 = $manager->publishChanges(
            $scope,
            $staff,
            new ChangeSet(1, [$nodeId => ['ru' => 2]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'rb-s2',
            'rb-op-2',
        );
        self::assertSame(2, $rel2->releaseNo);
        $this->get('https://main.example.test/')->assertStatus(200)->assertSee('Обновлённый заголовок');

        $rel3 = $manager->rollbackTo($scope, $staff, 1, 'rb-s3', operationKey: 'rb-op-3');
        self::assertSame(3, $rel3->releaseNo);
        self::assertSame(2, $rel3->baseReleaseNo);

        $this->get('https://main.example.test/')
            ->assertStatus(200)
            ->assertSee('Начальный заголовок')
            ->assertDontSee('Обновлённый заголовок');
    }

    public function test_throwing_observer_before_head_advance_rolls_back_full_transaction(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $nodeId = $this->createPageWithHeading($scope, $staff, 'atomic', 'Живая версия', 'at-p1');

        $prepare = $this->app->make(PrepareRelease::class);
        $cand1 = $prepare->handle(
            $scope,
            $staff,
            new ChangeSet(null, [$nodeId => ['ru' => 1]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'at-s1',
        );
        $this->app->make(PublishRelease::class)->handle($scope, $staff, PublishInput::fromCandidate($cand1, 'at-op-1'));

        $this->updateAndSealHeading($scope, $staff, $nodeId, 2, 'Откаченная версия', 'at-p2');
        $cand2 = $prepare->handle(
            $scope,
            $staff,
            new ChangeSet(1, [$nodeId => ['ru' => 2]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'at-s2',
        );

        $routesBefore = DB::table('pub_routes')->count();
        $auditBefore = DB::table('sys_audit_log')->count();
        $observer = new class implements PublishReleaseObserver
        {
            public function afterRoutes(int $releaseNo): void {}

            public function beforeHeadAdvance(int $releaseNo): void
            {
                throw new \RuntimeException('simulated_before_head_advance_failure');
            }

            public function afterHeadAdvance(int $releaseNo): void {}

            public function afterOutbox(int $releaseNo): void {}
        };

        $observedPublisher = new PublishRelease(
            releases: $this->app->make(ReleaseRepository::class),
            authorizer: $this->app->make(PublicationAuthorizer::class),
            documentRows: $this->app->make(DocumentRepository::class),
            compareImpact: $this->app->make(CompareImpact::class),
            candidates: $this->app->make(CandidateStore::class),
            events: $this->app->make(EventOutbox::class),
            placements: $this->app->make(ConfirmPlacements::class),
            snapshotVerifier: $this->app->bound(SnapshotVerifier::class) ? $this->app->make(SnapshotVerifier::class) : null,
            preparer: $prepare,
            auditLogger: $this->app->bound(AuditLogger::class) ? $this->app->make(AuditLogger::class) : null,
            observer: $observer,
        );

        try {
            $observedPublisher->handle($scope, $staff, PublishInput::fromCandidate($cand2, 'at-op-2'));
            self::fail('Expected simulated observer exception.');
        } catch (\RuntimeException $e) {
            self::assertSame('simulated_before_head_advance_failure', $e->getMessage());
        }

        self::assertSame(1, DB::table('pub_releases')->count());
        self::assertSame($routesBefore, DB::table('pub_routes')->count());
        self::assertSame($auditBefore, DB::table('sys_audit_log')->count());
        self::assertSame(1, DB::table('pub_release_heads')->where('site_id', $this->siteId)->value('release_no'));
        $this->get('https://main.example.test/atomic')
            ->assertStatus(200)
            ->assertSee('Живая версия')
            ->assertDontSee('Откаченная версия');
    }

    public function test_publication_authorizer_performs_single_lookup_without_sit_node_fallback(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $grantedStaff = $this->grantPublisherStaff();
        $ungrantedStaff = $this->createStaff();

        $realAuthorizer = $this->app->make(PublicationAuthorizer::class);
        self::assertSame($grantedStaff->principalId(), $realAuthorizer->assertAllowed($scope, $grantedStaff, 'publish')->principalId());
        try {
            $realAuthorizer->assertAllowed($scope, $ungrantedStaff, 'publish');
            self::fail('Expected ungranted staff to be denied.');
        } catch (PublicationException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }

        $spy = new class implements AccessChecker
        {
            /** @var list<array{entityKey: string, action: string}> */
            public array $calls = [];

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                $this->calls[] = ['entityKey' => $entityKey, 'action' => $action];

                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };

        $spyAuthorizer = new PublicationAuthorizer($spy);
        try {
            $spyAuthorizer->assertAllowed($scope, $ungrantedStaff, 'publish');
            self::fail('Expected spy AccessChecker denial.');
        } catch (PublicationException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }

        self::assertSame(
            [['entityKey' => 'cms.publication', 'action' => 'publish']],
            $spy->calls,
        );
    }

    private function grantPublisherStaff(?string $site = null): StaffUser
    {
        $staff = $this->createStaff();
        $azg = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $siteScope = AssignmentScopeRef::of('site', $site ?? $this->siteId);
        $azg->grantPermission('cms.document.write', on: $siteScope);
        $azg->grantPermission('cms.document.publish', on: $siteScope);
        $azg->grantPermission('cms.publication.publish', on: $siteScope);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        return $staff;
    }

    private function createPageWithHeading(
        ExecutionContext $scope,
        StaffUser $staff,
        string $slug,
        string $heading,
        string $opKey,
    ): string {
        $nodeId = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => $opKey.'-create',
            'slug' => $slug,
            'title' => $heading,
            'index' => true,
        ]);
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $nodeId,
            'ru',
            1,
            'r1',
            $opKey.'-draft',
            [[
                'op' => 'add',
                'slot' => 'main',
                'instance' => 'welcome',
                'type' => 'core.text-media',
                'variant' => 'default',
                'overrides' => ['heading' => $heading, 'text' => 'Текст страницы.'],
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($nodeId, 'ru', $draft->version));

        return $nodeId;
    }

    private function updateAndSealHeading(
        ExecutionContext $scope,
        StaffUser $staff,
        string $nodeId,
        int $expectedVersion,
        string $heading,
        string $opKey,
    ): void {
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $nodeId,
            'ru',
            $expectedVersion,
            'r1',
            $opKey.'-draft',
            [[
                'op' => 'set_field',
                'instance' => 'welcome',
                'fieldId' => 'heading',
                'value' => $heading,
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($nodeId, 'ru', $draft->version));
    }

    public function test_image_origin_refuses_legacy_slot_even_with_the_matching_url(): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'legacy-url'));
        $entry = $candidate->manifest->placements[0];
        self::assertIsArray($entry);
        $origin = 'https://main.example.test';
        $this->get($origin.$this->publishedImagePath($origin))->assertOk();

        foreach (['image', 'p1:2:ru:welcome:image', 'p1:1:ru::image'] as $slot) {
            $legacy = PreparedPlacement::fromManifest(['useId' => $slot] + $entry);
            DB::table('cms_med_placements')->where('id', $legacy->ref->id)->update(['slot_key' => $slot]);
            $path = MediaUrlBuilder::placementUrl($scope, $legacy);
            $response = $this->get($origin.$path, ['If-None-Match' => '*'])->assertNotFound();
            self::assertSame('', $response->baseResponse->getContent());
            self::assertFalse($response->headers->has('X-Accel-Redirect'));
        }
    }

    public function test_image_release_replays_and_serves_only_while_published_and_permitted(): void
    {
        [$scope, $staff, $manager, $candidate, $asset] = $this->prepareImageRelease();
        $entry = $candidate->manifest->placements[0];
        self::assertIsArray($entry);
        self::assertSame($asset->version, $entry['sourceVersion']);
        $input = PublishInput::fromCandidate($candidate, 'image-publish');
        self::assertSame(1, $manager->publish($scope, $staff, $input)->releaseNo);
        self::assertTrue($manager->publish($scope, $staff, $input)->replayed);
        self::assertCount(1, $manager->history($scope));
        self::assertSame(1, DB::table('cms_med_placements')->whereNotNull('first_published_at')->count());
        $origin = 'https://main.example.test';
        $imagePath = $this->publishedImagePath($origin);
        $url = $origin.$imagePath;
        $response = $this->get($url)->assertOk();
        $bytes = $response->baseResponse->getContent();
        self::assertIsString($bytes);
        self::assertNotSame($asset->sha256, hash('sha256', $bytes));
        $info = getimagesizefromstring($bytes);
        self::assertIsArray($info);
        self::assertSame(64, $info[0]);
        $response->assertHeader('Content-Type', $info['mime']);
        self::assertSame($bytes, $this->get($url)->assertOk()->baseResponse->getContent());
        $node = $entry['nodeId'];
        self::assertIsString($node);
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch($node, 'ru', 2, 'r1', 'draft-2', [[
            'op' => 'set_field', 'instance' => 'welcome', 'fieldId' => 'heading', 'value' => 'Next',
        ]]));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($node, 'ru', $draft->version));
        $changes = new ChangeSet(1, [$node => ['ru' => 2]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test');
        self::assertSame(2, $manager->publishChanges($scope, $staff, $changes, 'dam-2', 'dam-op-2')->releaseNo);
        $this->get($origin.'/')->assertOk()->assertSee('Next')->assertSee('Hero');
        self::assertSame(3, $manager->rollbackTo($scope, $staff, 1, 'dam-3', operationKey: 'dam-op-3')->releaseNo);
        $this->get($origin.'/')->assertOk()->assertSee('Start')->assertSee('Hero')->assertDontSee('Next');
        self::assertSame(1, $this->app->make(PlacementRepository::class)->markRevoked($scope, $entry['grantId']));
        $this->get($origin.'/')->assertOk()->assertDontSee('Hero')->assertDontSee($imagePath);
        $this->get($url, ['If-None-Match' => '*'])->assertNotFound();
    }

    /** @return array{ExecutionContext, StaffUser, PublicationManager, ReleaseCandidate, AssetRecord} */
    private function prepareImageRelease(): array
    {
        $this->app['config']->set('filesystems.default', 'local');
        $this->app['config']->set('filesystems.disks.local', ['driver' => 'local', 'root' => $this->directory.'/storage']);
        $this->app['config']->set('vaulter-media.disk', 'local');
        $this->app->forgetInstance('filesystem');
        DB::statement('SET search_path TO '.$this->appSchema.', public, pg_temp');
        foreach (['extra/vendors/vaulter/packages/media/database/migrations', 'core/dam/database/migrations/tenant', 'packages/media/database/migrations'] as $path) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => dirname(__DIR__, 3).'/'.$path, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        return $this->prepareImageOnHost('main.example.test');
    }

    /** @return array{ExecutionContext, StaffUser, PublicationManager, ReleaseCandidate, AssetRecord} */
    private function prepareImageOnHost(string $host): array
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff($scope->scope->scopeId);
        $this->app->make(AzGuard::class)->panel('admin')->for($staff)->grantPermission('media.asset.read', on: AssignmentScopeRef::of('site', $scope->scope->scopeId));
        $assets = $this->app->make(AssetManager::class);
        $img = imagecreatetruecolor(64, 64);
        self::assertInstanceOf(\GdImage::class, $img);
        $color = imagecolorallocate($img, 32, 142, 201);
        self::assertIsInt($color);
        imagefilledrectangle($img, 0, 0, 40, 40, $color);
        ob_start();
        imagejpeg($img, null, 85);
        $bytes = ob_get_clean();
        self::assertIsString($bytes);
        $asset = $assets->upload($scope, new AssetUpload('hero', 'hero.jpg', $bytes, 'image/jpeg', 'image', altDefault: 'Hero'));
        $node = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => ['operationKey' => 'home', 'slug' => 'home', 'title' => 'DAM', 'index' => true]);
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch($node, 'ru', 1, 'r1', 'draft-1', [[
            'op' => 'add', 'instance' => 'welcome', 'slot' => 'main', 'type' => 'core.text-media', 'variant' => 'default',
            'overrides' => ['heading' => 'Start', 'text' => 'Profile', 'image' => ['fileRef' => $asset->id, 'alt' => 'Hero', 'decorative' => false]],
        ]]));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($node, 'ru', $draft->version));
        $grant = $this->app->make(PreparePagePlacements::class)->prepareForFile($scope, $asset->id, $node, new ImageLocation('ru', 'welcome', 'image'));
        self::assertNotNull($grant);
        $manager = $this->app->make(PublicationManager::class);
        DB::table('site_sites')->where('site_id', $scope->scope->scopeId)->update(['enabled_locales' => '["en", "ru"]']);
        $changes = new ChangeSet(null, [$node => ['ru' => 1]], grants: [$grant], theme: 'agency', release: 'r1', canonicalDomain: $host, supportedLocales: ['en', 'ru']);

        return [$scope, $staff, $manager, $manager->prepare($scope, $staff, $changes, 'dam-1'), $asset];
    }

    #[TestWith(['med_files', 'visibility', 'protected'])]
    #[TestWith(['med_files', 'version', 0])]
    #[TestWith(['med_files', 'version', 2])]
    #[TestWith(['med_files', 'deleted_at', '2026-01-01 00:00:00'])]
    #[TestWith(['med_files', 'sha256', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'])]
    #[TestWith(['med_files', 'scope_id', '10000000-0000-4000-8000-000000000001'])]
    #[TestWith(['cms_med_placements', 'file_version', 2])]
    #[TestWith(['cms_med_placements', 'owner_kind', 'other'])]
    #[TestWith(['cms_med_placements', 'owner_id', 'neighbour'])]
    #[TestWith(['cms_med_placements', 'slot_key', 'other'])]
    #[TestWith(['cms_med_placements', 'visibility', 'private'])]
    #[TestWith(['cms_med_placements', 'file_id', '10000000-0000-4000-8000-000000000002'])]
    public function test_image_identity_cannot_drift_after_preparation(string $table, string $column, string|int $value): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $outbox = DB::table('sys_outbox_events')->count();
        self::assertSame(1, DB::table($table)->update([$column => $value]));
        try {
            $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'image-drift'));
            self::fail("A change of {$table}.{$column} must abort publication.");
        } catch (PublicationException $error) {
            self::assertSame('grant_changed', $error->errorCode);
            self::assertSame(409, $error->httpStatus);
        }
        $this->assertImageReleaseRolledBack($outbox);
    }

    #[TestWith(['private'])]
    #[TestWith(['revoke'])]
    #[TestWith(['permission'])]
    public function test_image_publication_observes_committed_denial_after_lock_wait(string $change): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $outbox = DB::table('sys_outbox_events')->count();
        $pid = DB::scalar('SELECT pg_backend_pid()');
        self::assertIsInt($pid);

        // A second application boots against the existing fixture without running its schema setup.
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            use AzGuard\AzGuard;
            use AzGuard\Kernel\Identity\AssignmentScopeRef;
            use Flex\Identity\Models\StaffUser;
            use Illuminate\Support\Facades\DB;
            use Tests\Support\AssembledAppTestCase;

            $worker = new class('block') extends AssembledAppTestCase {
                public function block(string $schema, string $installation, string $site, string $staff, string $change, int $pid): void
                {
                    $this->appSchema = $schema;
                    $this->installationId = $installation;
                    $this->app = $this->createApplication();
                    $this->enterSite($site);
                    DB::beginTransaction();
                    DB::statement("SET LOCAL lock_timeout = '5s'");
                    $row = match ($change) {
                        'private' => DB::table('med_files'),
                        'revoke' => DB::table('cms_med_placements'),
                        'permission' => DB::table('azg_panel_state')->where('panel', 'admin'),
                    };
                    if (!$row->lockForUpdate()->first()) {
                        throw new RuntimeException('Missing row to lock.');
                    }
                    echo 'locked';
                    $deadline = microtime(true) + 8;
                    while (!DB::scalar('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))', [$pid])) {
                        if (microtime(true) > $deadline) {
                            throw new RuntimeException('Publisher did not wait for the expected lock.');
                        }
                        usleep(10000);
                    }
                    match ($change) {
                        'private' => DB::table('med_files')->update(['visibility' => 'private']),
                        'revoke' => DB::table('cms_med_placements')->update(['revoked_at' => now()]),
                        'permission' => $this->app->make(AzGuard::class)->panel('admin')->for(StaffUser::query()->findOrFail($staff))
                            ->revokePermission('cms.publication.publish', on: AssignmentScopeRef::of('site', $site)),
                    };
                    DB::commit();
                }
            };
            $worker->block(...array_slice($argv, 1));
            PHP;
        $blocker = new Process([
            PHP_BINARY, '-r', $worker, $this->appSchema, $this->installationId,
            $this->siteId, $staff->principalId(), $change, (string) $pid,
        ], dirname(__DIR__, 3));
        $blocker->start();
        try {
            self::assertTrue($blocker->waitUntil(static fn (string $type, string $output): bool => $output === 'locked'), $blocker->getErrorOutput());
            $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'image-race'));
            self::fail('A committed denial must win over the waiting publication.');
        } catch (PublicationException $error) {
            self::assertSame($change === 'permission' ? 'forbidden' : 'grant_changed', $error->errorCode);
            self::assertSame($change === 'permission' ? 403 : 409, $error->httpStatus);
        } finally {
            self::assertSame(0, $blocker->wait(), $blocker->getErrorOutput());
        }
        $this->assertImageReleaseRolledBack($outbox);
    }

    public function test_image_candidate_is_bound_to_context_principal_and_browser(): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $outbox = DB::table('sys_outbox_events')->count();
        $input = PublishInput::fromCandidate($candidate, 'image-owner');
        foreach ([
            'installationId' => (string) Str::uuid7(),
            'scopeId' => $this->createSite('other'),
            'tenantId' => (string) Str::uuid7(),
            'appId' => (string) Str::uuid7(),
            'locale' => 'en',
            'restoreEpoch' => str_repeat('1', 64),
        ] as $dimension => $value) {
            $foreign = ExecutionContext::fromScalarProjection([$dimension => $value] + $scope->toScalarProjection());
            try {
                $manager->publish($foreign, $staff, $input);
                self::fail("Candidate accepted across {$dimension}.");
            } catch (PublicationException $error) {
                self::assertSame(404, $error->httpStatus, $dimension);
            }
        }
        $other = $this->grantPublisherStaff();
        try {
            $manager->publish($scope, $other, $input);
            self::fail('A second publisher cannot commit another owner’s candidate.');
        } catch (PublicationException $error) {
            self::assertSame('candidate_owner_mismatch', $error->errorCode);
        }
        $this->actingAs($staff, StaffUser::AUTH_GUARD);
        $browser = new PublishInput($input->operationKey, $input->baseReleaseNo, $input->revisions, $input->impactRef, $input->manifestRef, 'another-session');
        try {
            $manager->publish($scope, $staff, $browser);
            self::fail('A second session cannot commit this candidate.');
        } catch (PublicationException $error) {
            self::assertSame('candidate_session_mismatch', $error->errorCode);
        }
        $this->assertImageReleaseRolledBack($outbox);
    }

    public function test_failure_after_image_confirmation_rolls_back_outbox_and_allows_exact_retry(): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $input = PublishInput::fromCandidate($candidate, 'image-retry');
        $outbox = DB::table('sys_outbox_events')->count();
        $interrupt = true;
        DB::listen(static function (QueryExecuted $query) use (&$interrupt): void {
            if ($interrupt && str_contains(strtolower($query->sql), 'insert') && str_contains($query->sql, 'sys_outbox_events')) {
                $interrupt = false;
                self::assertSame(1, DB::table('cms_med_placements')->whereNotNull('first_published_at')->count());
                self::assertSame(1, DB::table('pub_release_heads')->value('release_no'));
                throw new \RuntimeException('interrupt_after_outbox_insert');
            }
        });
        try {
            $manager->publish($scope, $staff, $input);
            self::fail('Expected failure after the outbox insert.');
        } catch (\RuntimeException $error) {
            self::assertSame('interrupt_after_outbox_insert', $error->getMessage());
        }
        $this->assertImageReleaseRolledBack($outbox);
        self::assertFalse($manager->publish($scope, $staff, $input)->replayed);
        self::assertTrue($manager->publish($scope, $staff, $input)->replayed);
        self::assertSame(1, DB::table('pub_releases')->count());
        self::assertSame(1, DB::table('pub_release_heads')->value('release_no'));
        self::assertSame(1, DB::table('cms_med_placements')->whereNotNull('first_published_at')->count());
        self::assertSame($outbox + 1, DB::table('sys_outbox_events')->count());
    }

    private function assertImageReleaseRolledBack(int $outbox): void
    {
        self::assertSame(0, DB::transactionLevel());
        self::assertSame(1, DB::table('cms_revisions')->count());
        self::assertSame(0, DB::table('pub_releases')->count());
        self::assertSame(0, DB::table('pub_routes')->count());
        self::assertSame(0, DB::table('pub_release_heads')->whereNotNull('release_no')->count());
        self::assertSame(0, DB::table('cms_med_placements')->whereNotNull('first_published_at')->count());
        self::assertSame($outbox, DB::table('sys_outbox_events')->count());
    }

    public function test_image_receipt_requires_unchanged_input_and_current_media_permission(): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $site = AssignmentScopeRef::of('site', $this->siteId);
        $input = PublishInput::fromCandidate($candidate, 'image-confirm');
        $outbox = DB::table('sys_outbox_events')->count();

        $grants->revokePermission('media.asset.read', on: $site);
        try {
            $manager->publish($scope, $staff, $input);
            self::fail('A publisher without access to the image cannot confirm it.');
        } catch (PublicationException $error) {
            self::assertSame(403, $error->httpStatus);
        }
        $this->assertImageReleaseRolledBack($outbox);

        $grants->grantPermission('media.asset.read', on: $site);
        $receipt = $manager->publish($scope, $staff, $input);
        $changed = new PublishInput($input->operationKey, $input->baseReleaseNo, [], $input->impactRef, $input->manifestRef, $input->sessionId);
        try {
            $manager->publish($scope, $staff, $changed);
            self::fail('An empty revision map cannot replay the same key.');
        } catch (PublicationException $error) {
            self::assertSame('idempotency_conflict', $error->errorCode);
            self::assertSame(409, $error->httpStatus);
        }
        $grants->revokePermission('media.asset.read', on: $site);
        try {
            $manager->publish($scope, $staff, $input);
            self::fail('A receipt does not preserve media permission.');
        } catch (PublicationException $error) {
            self::assertSame(403, $error->httpStatus);
        }
        self::assertSame($receipt->eventId, DB::table('pub_releases')->soleValue('event_id'));
        self::assertSame($outbox + 1, DB::table('sys_outbox_events')->count());
        self::assertSame(1, DB::table('sys_outbox_events')->where('event_id', $receipt->eventId)->count());
    }

    public function test_image_recovery_replays_external_denial_and_rotates_epoch_for_both_sites(): void
    {
        [$main, $staff, $manager, $candidate, $asset] = $this->prepareImageRelease();
        $manager->publish($main, $staff, PublishInput::fromCandidate($candidate, 'image-main'));
        $peerId = $this->createSite('peer');
        DB::table('site_sites')->where('site_id', $peerId)->update(['account_id' => $main->tenantId]);
        $this->bindSiteHost($peerId, 'peer.example.test');
        $this->enterSite($peerId);
        [$peer, $publisher, $releases, $other, $copy] = $this->prepareImageOnHost('peer.example.test');
        $releases->publish($peer, $publisher, PublishInput::fromCandidate($other, 'image-peer'));
        self::assertNotSame($asset->id, $copy->id);
        self::assertNotNull($asset->blobId);
        self::assertSame($asset->blobId, $copy->blobId);
        self::assertSame(1, DB::table('v_blobs')->count());
        self::assertSame(2, DB::table('v_blob_references')->count());

        $mainOrigin = 'https://main.example.test';
        $peerOrigin = 'https://peer.example.test';
        $mainPath = $this->publishedImagePath($mainOrigin);
        $peerPath = $this->publishedImagePath($peerOrigin);
        self::assertNotSame($mainPath, $peerPath);
        $bytes = $this->get($peerOrigin.$peerPath)->assertOk()->assertHeader('Content-Type', 'image/webp')->baseResponse->getContent();
        self::assertIsString($bytes);
        self::assertSame($bytes, $this->get($mainOrigin.$mainPath)->assertOk()->baseResponse->getContent());
        $this->get($peerOrigin.$mainPath)->assertNotFound();
        $this->get($mainOrigin.$peerPath)->assertNotFound();

        $assets = $this->app->make(AssetManager::class);
        self::assertTrue($assets->delete($main, $asset->id));
        $this->get($mainOrigin.$mainPath)->assertNotFound();
        $this->get($mainOrigin.'/')->assertOk()->assertDontSee('Hero')->assertDontSee($mainPath);
        self::assertSame($asset->id, $assets->restore($main, $asset->id)->id);
        self::assertSame($mainPath, $this->publishedImagePath($mainOrigin));
        self::assertSame($bytes, $this->get($mainOrigin.$mainPath)->assertOk()->baseResponse->getContent());

        $ban = $this->app->make(RevokeAsset::class)->revoke($main, $asset->id, 'expired');
        self::assertFalse($ban->alreadyRevoked);
        $external = $this->directory.'/external-tombstones.json';
        self::assertNotFalse(file_put_contents($external, json_encode([[
            'id' => $ban->tombstoneId, 'installationId' => $ban->installationId, 'fileId' => $ban->fileId,
            'fileVersion' => $asset->version, 'scopeType' => $ban->scopeType, 'scopeId' => $ban->scopeId,
            'reason' => $ban->reason, 'revokedAt' => $ban->revokedAt->format('c'), 'restoreEpoch' => $ban->restoreEpoch,
        ]], JSON_THROW_ON_ERROR)));
        $this->get($mainOrigin.$mainPath, ['If-None-Match' => '*'])->assertNotFound();
        $this->get($mainOrigin.'/')->assertOk()->assertDontSee('Hero')->assertDontSee($mainPath);

        $control = $this->app->make(DatabaseScopeControl::class);
        $tenant = $this->app->make(TenantContextResolver::class)->current();
        $binding = $control->resolve($tenant->account);
        $closing = $control->close($main->tenantId, $binding->controlRevision);
        $closed = $control->drain($main->tenantId, $closing);

        // Simulate only the two pre-revocation rows in the disposable app schema.
        // Control and the external JSON record survive the simulated restore.
        self::assertSame(1, DB::table('med_tombstones')->where('id', $ban->tombstoneId)->delete());
        self::assertSame(1, DB::table('med_files')->where('id', $asset->id)->update(['status' => 'active', 'revoked_at' => null]));
        self::assertFalse($assets->isRevoked($main, $asset->id));
        foreach ([1, 0] as $expected) {
            self::assertSame(0, Artisan::call('flex:media:replay-tombstones', [
                '--epoch' => $binding->restoreEpoch, '--installation' => $this->installationId, '--source' => $external,
            ]));
            self::assertStringContainsString("imported={$expected}, reRevoked={$expected}", Artisan::output());
        }
        $epoch = bin2hex(random_bytes(32));
        $next = new PhysicalBinding($binding->deploymentId, $binding->bindingId, $binding->bindingGeneration, $binding->accountIncarnation, $epoch);
        $verifier = $this->app->make(PhysicalBindingVerifier::class);
        $control->reopen($main->tenantId, $closed, $next, static function (PhysicalBinding $proposed) use ($tenant, $verifier): bool {
            $verifier->verify($proposed, $tenant, DB::connection());

            return true;
        });
        self::assertSame($epoch, $control->resolve($tenant->account)->restoreEpoch);
        $this->app['config']->set('flexcms.restore_epoch', $epoch);
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: $epoch));

        foreach ([$mainOrigin.$mainPath, $peerOrigin.$peerPath] as $stale) {
            $response = $this->get($stale, ['If-None-Match' => '*'])->assertNotFound();
            self::assertSame('', $response->baseResponse->getContent());
            self::assertFalse($response->headers->has('X-Accel-Redirect'));
        }
        $this->get($mainOrigin.'/')->assertOk()->assertDontSee('Hero')->assertDontSee($mainPath);
        $restored = ExecutionContext::fromScalarProjection(['restoreEpoch' => $epoch] + $main->toScalarProjection());
        self::assertTrue($assets->isRevoked($restored, $asset->id));
        self::assertNull($this->app->make(PreparePagePlacements::class)->prepareForFile(
            $restored, $asset->id, 'home', new ImageLocation('ru', 'welcome', 'image'),
        ));
        try {
            $assets->openReadStream($restored, $asset->id);
            self::fail('An imported tombstone must block the original.');
        } catch (MediaRevokedException $denied) {
            self::assertSame(410, $denied->getCode());
        }
        $fresh = $this->publishedImagePath($peerOrigin);
        self::assertNotSame($peerPath, $fresh);
        self::assertSame($bytes, $this->get($peerOrigin.$fresh)->assertOk()->baseResponse->getContent());
        $restoredPeer = ExecutionContext::fromScalarProjection(['restoreEpoch' => $epoch] + $peer->toScalarProjection());
        $original = $assets->openReadStream($restoredPeer, $copy->id);
        try {
            $jpeg = stream_get_contents($original);
            self::assertIsString($jpeg);
            self::assertSame($asset->sha256, hash('sha256', $jpeg));
        } finally {
            fclose($original);
        }
        self::assertSame(2, DB::table('pub_release_heads')->where('release_no', 1)->count());
    }

    private function publishedImagePath(string $origin): string
    {
        $html = $this->get($origin.'/')->assertOk()->assertSee('Hero')->baseResponse->getContent();
        self::assertIsString($html);
        self::assertSame(1, preg_match('~<img[^>]*src="([^"]+)"~', $html, $match));
        self::assertArrayHasKey(1, $match);

        return $match[1] ?? throw new \RuntimeException('Expected an image address.');
    }

    public function test_image_preparation_cannot_cross_the_asset_account(): void
    {
        [$scope, , , , $asset] = $this->prepareImageRelease();
        $other = ExecutionContext::fromScalarProjection(['tenantId' => (string) Str::uuid7()] + $scope->toScalarProjection());
        $assets = $this->app->make(AssetManager::class);
        self::assertNull($assets->find($other, $asset->id));
        self::assertSame([], $assets->list($other)->items);
        self::assertFalse($assets->delete($other, $asset->id));
        self::assertTrue($assets->delete($scope, $asset->id));
        try {
            $assets->restore($other, $asset->id);
            self::fail('Cross-account restore.');
        } catch (MediaNotFoundException) {
            self::assertNotNull($assets->find($scope, $asset->id)?->deletedAt);
        }
        $this->expectException(MediaNotFoundException::class);
        $this->app->make(RevokeAsset::class)->revoke($other, $asset->id, 'cross-account');
    }

    public function test_image_rollback_must_not_substitute_a_new_source_version(): void
    {
        [$scope, $staff, $manager, $candidate, $asset] = $this->prepareImageRelease();
        $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'image-publish'));
        $node = array_key_first($candidate->manifest->documents);
        self::assertIsString($node);
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch($node, 'ru', 2, 'r1', 'draft-2', [[
            'op' => 'set_field', 'instance' => 'welcome', 'fieldId' => 'image', 'value' => null,
        ]]));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($node, 'ru', $draft->version));
        $manager->publishChanges($scope, $staff, new ChangeSet(1, [$node => ['ru' => 2]], release: 'r1'), 'remove', 'remove');
        self::assertSame([], $manager->loadManifest($scope)?->placements);
        DB::table('med_files')->where('id', $asset->id)->update(['version' => 2]);
        try {
            $manager->rollbackTo($scope, $staff, 1, 'rollback', operationKey: 'rollback');
            self::fail('Version 2 was never approved for this release.');
        } catch (PublicationException $error) {
            self::assertSame('grant_changed', $error->errorCode);
        }
        self::assertSame(2, $manager->currentHead($scope)->releaseNo);
        self::assertSame(1, DB::table('cms_med_placements')->count());
    }

    #[TestWith(['en', 'welcome', 'image'])]
    #[TestWith(['ru', 'other', 'image'])]
    #[TestWith(['ru', 'welcome', 'cover'])]
    public function test_image_preparation_refuses_misbound_receipts(string $locale, string $instance, string $field): void
    {
        [$scope, $staff, $manager, $candidate, $asset] = $this->prepareImageRelease();
        $node = array_key_first($candidate->manifest->documents);
        self::assertIsString($node);
        $wrong = $this->app->make(PreparePagePlacements::class)->prepareForFile(
            $scope, $asset->id, $node, new ImageLocation($locale, $instance, $field),
        );
        self::assertNotNull($wrong);
        $changes = new ChangeSet(null, [$node => ['ru' => 1]], grants: [$wrong], release: 'r1');
        $this->expectException(PublicationException::class);
        $this->expectExceptionMessage('grant_use_mismatch');
        $manager->prepare($scope, $staff, $changes, 'wrong');
    }

    #[TestWith(['missing'])]
    #[TestWith(['substituted'])]
    public function test_image_source_bytes_are_checked_on_commit_and_on_every_read(string $damage): void
    {
        [$scope, $staff, $manager, $candidate, $asset] = $this->prepareImageRelease();
        $assets = $this->app->make(AssetManager::class);
        self::assertNotNull($asset->blobId);
        $key = $assets->blobStorageKey($asset->blobId);
        self::assertIsString($key);
        $file = $this->directory.'/storage/'.$key;
        $original = file_get_contents($file);
        self::assertIsString($original);
        $corrupt = static function () use ($damage, $file, $original): void {
            if ($damage === 'missing') {
                self::assertTrue(unlink($file));
            } else {
                self::assertSame(strlen($original), file_put_contents($file, str_repeat('x', strlen($original))));
            }
        };
        $corrupt();
        $outbox = DB::table('sys_outbox_events')->count();
        $input = PublishInput::fromCandidate($candidate, 'image-bytes');
        try {
            $manager->publish($scope, $staff, $input);
            self::fail('Invalid original accepted.');
        } catch (PublicationException $error) {
            self::assertSame('grant_changed', $error->errorCode);
        }
        $this->assertImageReleaseRolledBack($outbox);
        self::assertSame(strlen($original), file_put_contents($file, $original));
        $manager->publish($scope, $staff, $input);
        $origin = 'https://main.example.test';
        $url = $this->publishedImagePath($origin);
        $this->get($origin.$url)->assertOk();
        $corrupt();
        $this->get($origin.'/')->assertOk()->assertDontSee($url)->assertDontSee('Hero');
        $this->get($origin.$url, ['If-None-Match' => '*'])->assertNotFound()->assertContent('');
    }

    public function test_image_use_in_the_picker_keeps_the_actual_location(): void
    {
        [$scope, , , $candidate, $asset] = $this->prepareImageRelease();
        $picker = $this->app->make(AssetPicker::class);
        $english = ExecutionContext::fromScalarProjection(['locale' => 'en'] + $scope->toScalarProjection());
        $uses = $picker->uses($english, $asset->id);
        self::assertCount(1, $uses);
        self::assertSame([
            'nodeId' => array_key_first($candidate->manifest->documents),
            'locale' => 'ru', 'instance' => 'welcome', 'slot' => 'image',
        ], $uses[0]->toLegacyArray()['locations'][0]);
    }

    public function test_approval_preserves_exact_handles_and_expires_across_restores(): void
    {
        [$scope] = $this->prepareImageRelease();
        $revisions = ['Home' => ['ru' => 1], 'home' => ['ru' => 2]];
        $impact = ['currentReleaseNo' => null, 'candidateRevisions' => $revisions, 'added' => 2, 'updated' => 0, 'removed' => 0, 'pendingCount' => 2];
        $items = RequestReleaseApprovalOperation::buildApprovalItems($scope, $impact, 'agency', 'b1');
        self::assertSame($revisions, $items[0]['candidateRevisions']);
        foreach (['restoreEpoch' => str_repeat('c', 64), 'appId' => (string) Str::uuid7(), 'tenantId' => (string) Str::uuid7(), 'locale' => 'en'] as $key => $value) {
            $changed = ExecutionContext::fromScalarProjection([$key => $value] + $scope->toScalarProjection());
            self::assertNotSame($items, RequestReleaseApprovalOperation::buildApprovalItems($changed, $impact, 'agency', 'b1'));
        }
    }

    public function test_image_approval_cannot_substitute_an_unpinned_file(): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $approval = new ApprovalConsumption('batch', str_repeat('a', 64));
        $input = PublishInput::fromCandidate($candidate, 'image-approval', $approval);
        $outbox = DB::table('sys_outbox_events')->count();
        try {
            $manager->publish($scope, $staff, $input);
            self::fail('Document approvals do not pin new image bytes.');
        } catch (PublicationException $error) {
            self::assertSame('unapproved_media', $error->errorCode);
        }
        $this->assertImageReleaseRolledBack($outbox);
    }

    public function test_image_approval_binds_the_committed_revisions_and_retains_the_published_file(): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'image-initial'));
        $node = array_key_first($candidate->manifest->documents);
        self::assertIsString($node);
        $this->updateAndSealHeading($scope, $staff, $node, 2, 'Approved', 'heading-2');
        [$approval, $url, $payload] = $this->approveImageRelease($scope, $staff);

        $outbox = DB::table('sys_outbox_events')->count();
        $status = static fn (): mixed => DB::table('sys_workflow_approvals')->where('id', $approval->batchId)->value('status');
        // A local caller knows the approved hash but submits the previous revision.
        $wrong = new ChangeSet(1, [$node => ['ru' => 1]], release: 'r1');
        try {
            $manager->publishChanges($scope, $staff, $wrong, 'review', 'wrong-revision', $approval);
            self::fail('The published revision must match the one reviewed by staff.');
        } catch (PublicationException $error) {
            self::assertSame('approval_batch_payload_mismatch', $error->errorCode);
            self::assertSame(409, $error->httpStatus);
        }
        $altered = new ChangeSet(1, [$node => ['ru' => 2]], release: 'r1',
            lockedValuesByInstance: ['welcome' => ['heading' => 'Changed']]);
        try {
            $manager->publishChanges($scope, $staff, $altered, 'review', 'altered', $approval);
            self::fail('A caller cannot override approved content at the same revision.');
        } catch (PublicationException $error) {
            self::assertSame('approval_batch_payload_mismatch', $error->errorCode);
        }
        $theme = new ChangeSet(1, [$node => ['ru' => 2]], theme: 'showcase');
        try {
            $manager->publishChanges($scope, $staff, $theme, 'review', 'other-theme', $approval);
            self::fail('A caller cannot replace the approved theme.');
        } catch (PublicationException $error) {
            self::assertSame('approval_batch_payload_mismatch', $error->errorCode);
        }
        self::assertSame('approved', $status());
        self::assertSame(1, $manager->currentHead($scope)->releaseNo);
        self::assertSame($outbox, DB::table('sys_outbox_events')->count());

        $this->postJson($url.'/execute', $payload)->assertOk()->assertJson(['status' => 'executed', 'releaseNo' => 2]);
        $this->postJson($url.'/execute', $payload)->assertStatus(409)->assertJson(['code' => 'approval_batch_payload_mismatch']);
        self::assertSame('executed', $status());
        $published = $manager->loadManifest($scope);
        self::assertNotNull($published);
        self::assertSame(2, $published->documents[$node]['ru']);
        self::assertSame(['en', 'ru'], $published->supportedLocales);
        self::assertEquals($candidate->manifest->placements, $published->placements);
        self::assertSame(1, DB::table('cms_med_placements')->whereNotNull('first_published_at')->count());
        self::assertSame($outbox + 1, DB::table('sys_outbox_events')->count());
    }

    public function test_revocation_after_preparation_rolls_back_approval_consumption(): void
    {
        [$scope, $staff, $manager, $candidate] = $this->prepareImageRelease();
        $manager->publish($scope, $staff, PublishInput::fromCandidate($candidate, 'image-initial'));
        [$approval] = $this->approveImageRelease($scope, $staff);
        $changes = new ChangeSet(1, $candidate->manifest->documents, release: 'r1');
        $pending = $manager->prepare($scope, $staff, $changes, 'review');
        $grant = $pending->manifest->placements[0];
        self::assertIsArray($grant);
        self::assertIsString($grant['grantId']);
        self::assertSame(1, $this->app->make(PlacementRepository::class)->markRevoked($scope, $grant['grantId']));
        $outbox = DB::table('sys_outbox_events')->count();
        try {
            $manager->publish($scope, $staff, PublishInput::fromCandidate($pending, 'revoked', $approval));
            self::fail('Approval cannot restore a revoked placement.');
        } catch (PublicationException $error) {
            self::assertSame('grant_changed', $error->errorCode);
        }
        self::assertSame('approved', DB::table('sys_workflow_approvals')->where('id', $approval->batchId)->value('status'));
        self::assertSame(1, $manager->currentHead($scope)->releaseNo);
        self::assertSame($outbox, DB::table('sys_outbox_events')->count());
    }

    /** @return array{ApprovalConsumption, string, array{token: string, payloadHash: string}} */
    private function approveImageRelease(ExecutionContext $scope, StaffUser $staff): array
    {
        self::assertSame(0, Artisan::call('migrate', [
            '--path' => dirname(__DIR__, 3).'/core/workflow/database/migrations/tenant',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());
        $request = $this->app->make(RequestReleaseApprovalOperation::class)->handle($scope, $staff, releaseId: 'r1');
        $link = $request['elicitation'];
        $approval = new ApprovalConsumption($link['batchId'], $link['payloadHash']);
        $url = 'https://main.example.test/admin/approvals/'.$approval->batchId;
        $payload = ['token' => $link['elicitationToken'], 'payloadHash' => $approval->payloadHash];
        $this->postJson($url.'/decide', $payload + ['decision' => 'approve'])->assertOk();
        $this->enterSite($this->siteId);

        return [$approval, $url, $payload];
    }

    public function test_a_page_imported_from_a_site_bundle_stays_readable_and_publishable(): void
    {
        DB::statement('SET search_path TO '.$this->appSchema.', public, pg_temp');
        $root = dirname(__DIR__, 3);
        foreach ([
            'extra/vendors/vaulter/packages/media/database/migrations', 'core/dam/database/migrations/tenant', 'packages/media/database/migrations',
            'core/foundation/database/migrations/tenant', 'packages/forms/database/migrations', 'packages/bundle/database/migrations',
        ] as $path) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $root.'/'.$path, '--realpath' => true, '--force' => true]), Artisan::output());
        }
        $source = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPageWithHeading($source, $staff, 'moved', 'Перенос', 'bundle');
        $this->app->make(PublishRelease::class)->handle($source, $staff, PublishInput::fromCandidate(
            $this->app->make(PrepareRelease::class)->handle($source, $staff, new ChangeSet(
                null, [$page => ['ru' => 1]], release: 'r1', canonicalDomain: 'main.example.test',
            )), 'bundle-source',
        ));
        $archive = $this->app->make(SiteBundleExporter::class)->exportToArchive($source, $this->directory.'/site.zip');

        $target = $this->createSite('moved');
        DB::table('site_sites')->where('site_id', $target)->update(['account_id' => $source->tenantId]);
        $this->bindSiteHost($target, 'moved.example.test');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $target);
        $this->enterSite($target);
        $scope = $this->app->make(ExecutionContext::class);
        $report = $this->app->make(SiteBundleImporter::class)->importFromArchive(
            $scope, $staff, $archive['archivePath'], approvedDigest: $archive['manifest']->bundleDigest,
        );
        $original = DB::table('cms_documents')->where('site_id', $this->siteId)->where('handle', $page)->value('document_id');
        $copy = DB::table('cms_documents')->where('site_id', $target)->where('handle', $page)->value('document_id');
        self::assertNotSame($original, $copy);
        self::assertSame($copy, $report->documentIdMap[$original]);
        $revision = $this->app->make(DocumentRepository::class)->read($scope, new RevisionKey(new DocumentKey($scope, $page, 'ru'), 1));
        self::assertInstanceOf(PageBody::class, $revision->body);
        $candidate = $this->app->make(PrepareRelease::class)->handle($scope, $staff, new ChangeSet(
            1, [$page => ['ru' => 1]], release: 'r1', canonicalDomain: 'moved.example.test',
        ));
        $receipt = $this->app->make(PublishRelease::class)->handle($scope, $staff, PublishInput::fromCandidate($candidate, 'bundle-target'));
        self::assertSame(2, $receipt->releaseNo);
        $this->get('https://moved.example.test/moved')->assertOk()->assertSee('Перенос');
    }

    public function test_transfer_pins_the_published_revision_without_recreating_source_access(): void
    {
        [$source, $staff, $manager, $candidate, $asset] = $this->prepareImageRelease();
        self::assertSame(0, Artisan::call('migrate', ['--path' => 'packages/bundle/database/migrations', '--force' => true]), Artisan::output());
        $manager->publish($source, $staff, PublishInput::fromCandidate($candidate, 'image-initial'));
        $node = array_key_first($candidate->manifest->documents);
        self::assertIsString($node);
        $this->updateAndSealHeading($source, $staff, $node, 2, 'Never published', 'unpublished');
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);
        $transfer = $this->app->make(PageDraftTransfer::class);
        $json = $transfer->export($source, $staff, $node);
        self::assertStringContainsString('Start', $json);
        foreach (['Never published', $asset->id, $asset->sha256, 'fileRef', 'grantId', 'image/jpeg'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $json);
        }
        $entry = $candidate->manifest->placements[0];
        self::assertIsArray($entry);
        self::assertIsString($entry['grantId']);
        self::assertSame(1, $this->app->make(PlacementRepository::class)->markRevoked($source, $entry['grantId']));
        $this->app->make(RevokeAsset::class)->revoke($source, $asset->id, 'expired');
        self::assertSame($json, $transfer->export($source, $staff, $node));

        $target = $this->createSite('recipient');
        $this->bindSiteHost($target, 'recipient.example.test');
        $this->enterSite($target);
        $ctx = $this->app->make(ExecutionContext::class);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $target);
        $job = (string) Str::uuid7();
        $digest = hash('sha256', $json);
        $before = DB::table('sys_outbox_events')->count();
        $malformed = str_replace('"instance":"welcome"', '"instance":"welcome","image":{"fileRef":"local"}', $json);
        try {
            $transfer->import($ctx, $staff, $malformed, hash('sha256', $malformed), $job);
            self::fail('Even a reviewed text copy cannot carry a file reference.');
        } catch (BundleException $failure) {
            self::assertSame('invalid_page_block', $failure->errorCode);
        }
        $invalid = str_replace('"instance":"welcome"', '"instance":"bad instance"', $json);
        try {
            $transfer->import($ctx, $staff, $invalid, hash('sha256', $invalid), $job);
            self::fail('Content validation must roll back both the new document and the job.');
        } catch (ContentException $failure) {
            self::assertSame('invalid_instance', $failure->errorCode);
        }
        self::assertSame(0, DB::table('cms_documents')->where('site_id', $target)->count());
        self::assertSame(0, DB::table('bnd_jobs')->where('site_id', $target)->count());
        $copy = $transfer->import($ctx, $staff, $json, $digest, $job);
        self::assertNotSame($node, $copy);
        $documents = $this->app->make(DocumentRepository::class);
        $draft = $documents->readDraft($ctx, new DocumentKey($ctx, $copy, 'ru'));
        self::assertNotNull($draft);
        self::assertInstanceOf(PageBody::class, $draft->body);
        $block = $draft->body->slots['main']->placements[0];
        self::assertEquals(['heading' => 'Start', 'text' => 'Profile'], $block->overrides);
        self::assertNull($block->preset);
        self::assertFalse($draft->body->seo['index']);
        $edit = $this->app->make(SaveDraft::class)->handle($ctx, $staff, new DraftPatch($copy, 'ru', $draft->version, 'r1', 'local-edit', [[
            'op' => 'set_field', 'instance' => 'welcome', 'fieldId' => 'heading', 'value' => 'Local edit',
        ]]));
        self::assertSame($copy, $transfer->import($ctx, $staff, $json, $digest, $job));
        self::assertSame($edit->version, $documents->readDraft($ctx, new DocumentKey($ctx, $copy, 'ru'))?->version);
        $jobs = $this->app->make(BundleJobRepository::class);
        $receipt = $jobs->findJob($job);
        self::assertNotNull($receipt);
        self::assertNotNull($receipt->report);
        $jobs->markCompleted($job, ['digest' => str_repeat('0', 64)] + $receipt->report);
        try {
            $transfer->import($ctx, $staff, $json, $digest, $job);
            self::fail('A damaged receipt must be reconciled before returning the document.');
        } catch (BundleException $failure) {
            self::assertSame('idempotency_conflict', $failure->errorCode);
        }
        $jobs->markCompleted($job, $receipt->report);
        self::assertSame($copy, $transfer->import($ctx, $staff, $json, $digest, $job));
        $bad = str_replace('Start', 'Changed', $json);
        foreach ([
            [$ctx, '{', hash('sha256', '{'), 'invalid_page_transfer'],
            [$ctx, $bad, $digest, 'page_digest_mismatch'],
            [$ctx, $bad, hash('sha256', $bad), 'idempotency_conflict'],
            [ExecutionContext::fromScalarProjection(['restoreEpoch' => str_repeat('b', 64)] + $ctx->toScalarProjection()), $json, $digest, 'forbidden'],
            [ExecutionContext::fromScalarProjection(['appId' => (string) Str::uuid7()] + $ctx->toScalarProjection()), $json, $digest, 'forbidden'],
            [$source, $json, $digest, 'forbidden'],
        ] as [$scope, $input, $hash, $code]) {
            try {
                $transfer->import($scope, $staff, $input, $hash, $job);
                self::fail('An import receipt cannot move to another scope or payload.');
            } catch (BundleException $failure) {
                self::assertSame($code, $failure->errorCode);
            }
        }
        StaffUser::query()->whereKey($staff->id)->update(['is_active' => false]);
        try {
            $transfer->import($ctx, $staff, $json, $digest, $job);
            self::fail('A replay must require current staff permissions.');
        } catch (BundleException $failure) {
            self::assertSame(403, $failure->status);
        }
        self::assertSame(1, DB::table('cms_documents')->where('site_id', $target)->count());
        self::assertSame(1, DB::table('bnd_jobs')->where('site_id', $target)->count());
        foreach (['pub_releases', 'pub_release_heads', 'cms_med_placements', 'cms_revisions'] as $table) {
            self::assertSame(0, DB::table($table)->where('site_id', $target)->count());
        }
        self::assertSame(0, DB::table('med_files')->where('scope_id', $target)->count());
        self::assertSame($before, DB::table('sys_outbox_events')->count());
        $this->get('https://recipient.example.test/')->assertNotFound();
    }

    public function test_uuid_manifest_impact_rollback_and_scheduler_identity_alignment(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPageWithHeading($scope, $staff, 'legacy-uuid', 'Версия 1', 'legacy-uuid-1');
        $uuid = (string) DB::table('cms_documents')->where('handle', $page)->value('document_id');

        // Release 1 uses the UUID key (legacy manifest shape).
        $manager = $this->app->make(PublicationManager::class);
        $rows = $this->app->make(ReleaseRepository::class);
        $r1Docs = [$uuid => ['ru' => 1]];
        $r1Manifest = Manifest::create(
            installationId: $scope->installationId,
            siteId: $scope->scope->scopeId,
            locale: $scope->locale,
            releaseNo: 1,
            baseReleaseNo: null,
            release: 'r1',
            theme: 'agency',
            documents: $r1Docs,
            routes: [],
            canonicalDomain: 'main.example.test',
            supportedLocales: ['ru'],
        );
        $rows->lockHead($scope);
        $rows->insertRelease($scope, $r1Manifest, 'legacy-op-1', hash('sha256', '1'), $staff->principalId(), hash('sha256', '1'), (string) Str::uuid7(), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        self::assertTrue($rows->advance($scope, new ExpectedHead(null), $r1Manifest));

        // Seal revision 2 (latestPageRevisions returns handle key).
        $this->updateAndSealHeading($scope, $staff, $page, 2, 'Версия 2', 'legacy-uuid-2');

        $impact = $this->app->make(InspectReleaseImpactOperation::class)->handle($scope);
        self::assertSame(0, $impact['added']);
        self::assertSame(1, $impact['updated']);
        self::assertSame([$uuid => ['ru' => 2]], $impact['candidateRevisions']);

        // Publish r2 using the tool operation (must not throw duplicate_document).
        $this->app->make(PublishReleaseToolOperation::class)->handle($scope, $staff);
        self::assertSame([$uuid => ['ru' => 2]], $manager->loadManifest($scope)?->documents);

        // Create a handle-keyed release 3, then rollback to UUID-keyed release 1.
        $r3Manifest = Manifest::create(
            installationId: $scope->installationId,
            siteId: $scope->scope->scopeId,
            locale: $scope->locale,
            releaseNo: 3,
            baseReleaseNo: 2,
            release: 'r1',
            theme: 'agency',
            documents: [$page => ['ru' => 2]],
            routes: [],
            canonicalDomain: 'main.example.test',
            supportedLocales: ['ru'],
        );
        $rows->insertRelease($scope, $r3Manifest, 'legacy-op-3', hash('sha256', '3'), $staff->principalId(), hash('sha256', '3'), (string) Str::uuid7(), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        self::assertTrue($rows->advance($scope, new ExpectedHead(2), $r3Manifest));

        $rollback = $manager->rollbackTo($scope, $staff, 1, 'rollback-uuid-handle');
        self::assertSame(4, $rollback->releaseNo);
        self::assertSame([$page => ['ru' => 1]], $manager->loadManifest($scope)?->documents);

        // Scheduled publish by uppercase UUID and unpublish by handle against UUID-keyed release.
        $this->updateAndSealHeading($scope, $staff, $page, 3, 'Версия 3', 'legacy-uuid-3');
        $rows->advance($scope, new ExpectedHead(4), $r1Manifest);
        $scheduler = $this->app->make(ScheduledReleaseHandler::class);
        $makeDelivery = static fn (string $kind, string $docId, string $key): WakeupDelivery => new WakeupDelivery(
            request: new WakeupRequest(
                scope: new DataScope($scope->installationId, $scope->tenantId, $scope->scope->scopeId, 'b1', 1, '1', $scope->restoreEpoch, 'user', $staff->principalId()),
                kind: $kind,
                handlerVersion: ScheduledReleaseHandler::HANDLER_VERSION,
                requestKey: $key,
                fireAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                window: null,
                payload: new JsonDocument(json_encode(['context' => $scope->toScalarProjection(), 'actorId' => $staff->principalId(), 'documentId' => $docId], JSON_THROW_ON_ERROR)),
            ),
            context: new TenantContext(new AccountRef($scope->tenantId, '1', 'active', [], []), boxed: true),
            generation: 1,
            attempt: 1,
            idempotencyKey: $key,
        );
        // Release 1 is currently active (releaseNo 1) — advance to release 5 with UUID key first so releaseNo is monotonic.
        $r5Manifest = Manifest::create(
            installationId: $scope->installationId,
            siteId: $scope->scope->scopeId,
            locale: $scope->locale,
            releaseNo: 5,
            baseReleaseNo: 4,
            release: 'r1',
            theme: 'agency',
            documents: [$uuid => ['ru' => 2]],
            routes: [],
            canonicalDomain: 'main.example.test',
            supportedLocales: ['ru'],
        );
        $rows->insertRelease($scope, $r5Manifest, 'legacy-op-5', hash('sha256', '5'), $staff->principalId(), hash('sha256', '5'), (string) Str::uuid7(), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        self::assertTrue($rows->advance($scope, new ExpectedHead(1), $r5Manifest));

        $scheduler->handle($makeDelivery(ScheduledReleaseHandler::KIND_PUBLISH, strtoupper($uuid), 'sched-uuid-pub'));
        self::assertSame([$uuid => ['ru' => 3]], $manager->loadManifest($scope)?->documents);

        $scheduler->handle($makeDelivery(ScheduledReleaseHandler::KIND_UNPUBLISH, $page, 'sched-handle-unpub'));
        self::assertSame([], $manager->loadManifest($scope)->documents);
    }

    public function test_first_release_by_uuid_keeps_internal_uuid_references_and_numeric_handles(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $parent = $this->createPageWithHeading($scope, $staff, 'uuid-parent', 'Родитель', 'uuid-parent-1');
        $parentUuid = (string) DB::table('cms_documents')->where('handle', $parent)->value('document_id');

        // Child page with parentId set to parent's UUID.
        $dm = new DocumentManager(DB::connection());
        $dm->create($scope, new NewDocument(handle: 'uuid-child', kind: NodeKind::Page, locale: 'ru', slug: 'uuid-child', title: 'Ребёнок'));
        $rows = new SeedDocuments(DB::connection());
        $rows->draft($scope, 'uuid-child', ['parentId' => $parentUuid, 'slug' => 'uuid-child', 'seo' => ['title' => 'Ребёнок', 'index' => true], 'slots' => ['main' => []]]);
        $rows->seal($scope, 'uuid-child');
        $childUuid = (string) DB::table('cms_documents')->where('handle', 'uuid-child')->value('document_id');

        // Menu targeting child page by UUID.
        $dm->create($scope, new NewDocument(handle: 'uuid-menu', kind: NodeKind::Menu, locale: 'ru', slug: 'uuid-menu', title: 'Меню'));
        $rows->draft($scope, 'uuid-menu', ['items' => [['label' => 'Child', 'nodeId' => $childUuid]]]);
        $rows->seal($scope, 'uuid-menu');
        $menuUuid = (string) DB::table('cms_documents')->where('handle', 'uuid-menu')->value('document_id');

        $manager = $this->app->make(PublicationManager::class);
        $manager->publishChanges($scope, $staff, new ChangeSet(null, [
            $parentUuid => ['ru' => 1],
            $childUuid => ['ru' => 1],
            $menuUuid => ['ru' => 1],
        ]), 'first-uuid-refs');

        $manifest = $manager->loadManifest($scope) ?? self::fail('Expected manifest.');
        self::assertSame([$parent => ['ru' => 1], 'uuid-child' => ['ru' => 1], 'uuid-menu' => ['ru' => 1]], $manifest->documents);

        // Numeric handle '0' and '100' publish, serialize as JSON object, and audit cleanly.
        $dm->create($scope, new NewDocument(handle: '0', kind: NodeKind::Page, locale: 'ru', slug: '0', title: 'Zero'));
        $rows->draft($scope, '0', ['slug' => 'zero', 'seo' => ['title' => 'Zero', 'index' => true], 'slots' => ['main' => []]]);
        $rows->seal($scope, '0');
        $dm->create($scope, new NewDocument(handle: '100', kind: NodeKind::Page, locale: 'ru', slug: '100', title: 'Hundred'));
        $rows->draft($scope, '100', ['slug' => 'hundred', 'seo' => ['title' => 'Hundred', 'index' => true], 'slots' => ['main' => []]]);
        $rows->seal($scope, '100');

        $manager->publishChanges($scope, $staff, new ChangeSet($manifest->releaseNo, ['0' => ['ru' => 1], '100' => ['ru' => 1]]), 'numeric-handles'); // @phpstan-ignore argument.type (PHP coerces numeric string keys '0'/'100' to int)
        $zeroManifest = Manifest::create(
            installationId: $scope->installationId,
            siteId: $scope->scope->scopeId,
            locale: 'ru',
            releaseNo: 1,
            baseReleaseNo: null,
            release: 'r1',
            theme: 'agency',
            documents: ['0' => ['ru' => 1]], // @phpstan-ignore argument.type (PHP coerces numeric string key '0' to int)
            routes: [],
            canonicalDomain: 'main.example.test',
            supportedLocales: ['ru'],
        );
        self::assertStringContainsString('"documents":{"0":{"ru":1}}', $zeroManifest->canonicalJson());
        $decodedZero = (new StrictJsonDecoder)->decodeObject($zeroManifest->canonicalJson());
        $rebuiltZero = Manifest::fromArray($decodedZero);
        self::assertSame($zeroManifest->documents, $rebuiltZero->documents);
        self::assertSame($zeroManifest->manifestHash, $rebuiltZero->manifestHash);
        $audit = $this->app->make(AuditSeoOperation::class)->handle($scope);
        self::assertGreaterThanOrEqual(2, $audit['pagesAudited']);
    }

    public function test_publish_rejects_incomplete_candidate_revision_hashes_and_approval_normalizes_empty_theme(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPageWithHeading($scope, $staff, 'hash-check', 'Проверка', 'hash-check-1');

        $prepare = $this->app->make(PrepareRelease::class);
        $publish = $this->app->make(PublishRelease::class);
        $candidates = $this->app->make(CandidateStore::class);

        $candidate = $prepare->handle($scope, $staff, new ChangeSet(null, [$page => ['ru' => 1]]), 'hash-check-session');
        $tampered = new ReleaseCandidate(
            candidateId: $candidate->candidateId,
            impactRef: $candidate->impactRef,
            scope: $candidate->scope,
            ownerId: $candidate->ownerId,
            permissionVersion: $candidate->permissionVersion,
            release: $candidate->release,
            theme: $candidate->theme,
            baseReleaseNo: $candidate->baseReleaseNo,
            nextReleaseNo: $candidate->nextReleaseNo,
            changeSet: $candidate->changeSet,
            manifest: $candidate->manifest,
            impact: $candidate->impact,
            routeMap: $candidate->routeMap,
            inputHash: $candidate->inputHash,
            preparedAt: $candidate->preparedAt,
            expiresAt: $candidate->expiresAt,
            sessionId: $candidate->sessionId,
            revisionHashes: [],
            fallbackPackage: $candidate->fallbackPackage,
            catalogVerifications: $candidate->catalogVerifications,
        );
        $candidates->put($tampered);

        try {
            $publish->handle($scope, $staff, PublishInput::fromCandidate($tampered, 'op-tampered-hash'));
            self::fail('Incomplete revisionHashes must be rejected.');
        } catch (PublicationException $error) {
            self::assertSame('revision_changed', $error->errorCode);
        }

        // Empty/whitespace theme and releaseId in RequestReleaseApprovalOperation normalize to defaults.
        self::assertSame(0, Artisan::call('migrate', [
            '--path' => dirname(__DIR__, 3).'/core/workflow/database/migrations/tenant',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());
        $approval = $this->app->make(RequestReleaseApprovalOperation::class)->handle($scope, $staff, 'note', '   ', '');
        self::assertArrayHasKey('payloadHash', $approval);
        $batch = $this->app->make(ApprovalBatchRepository::class)->findById(
            batchId: (string) $approval['elicitation']['batchId'],
            installationId: $scope->installationId,
            scopeType: $scope->scope->scopeType,
            scopeId: $scope->scope->scopeId,
        );
        self::assertSame('agency', $batch?->items[0]['theme'] ?? null);
        self::assertSame('r1', $batch?->items[0]['releaseId'] ?? null);
    }

    public function test_theme_defaults_survive_next_release_and_layer_changes_appear_in_impact(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $first = $this->createPageWithHeading($scope, $staff, 'first-theme', 'Первый', 'theme-inst-1');
        $second = $this->createPageWithHeading($scope, $staff, 'second-theme', 'Второй', 'theme-inst-2');

        $prepare = $this->app->make(PrepareRelease::class);
        $publish = $this->app->make(PublishRelease::class);

        $cand1 = $prepare->handle($scope, $staff, new ChangeSet(
            null,
            [$first => ['ru' => 1]],
            theme: 'agency',
            release: 'r1',
            themeDefaultsByBlock: ['core.heading' => ['text' => 'Custom Default']],
        ), 'theme-s1');
        self::assertSame('Custom Default', $cand1->manifest->themeDefaults['core.heading']['text'] ?? null);
        $publish->handle($scope, $staff, PublishInput::fromCandidate($cand1, 'theme-op-1'));

        // Release 2 publishes another page without explicitly re-specifying themeDefaultsByBlock.
        $cand2 = $prepare->handle($scope, $staff, new ChangeSet(
            1,
            [$second => ['ru' => 1]],
            theme: 'agency',
            release: 'r1',
        ), 'theme-s2');
        self::assertSame('Custom Default', $cand2->manifest->themeDefaults['core.heading']['text'] ?? null);
        $publish->handle($scope, $staff, PublishInput::fromCandidate($cand2, 'theme-op-2'));

        // Release 3 changes only lockedValuesByInstance on an unchanged page revision -> impact must include it.
        $cand3 = $prepare->handle($scope, $staff, new ChangeSet(
            2,
            [],
            theme: 'agency',
            release: 'r1',
            lockedValuesByInstance: ['welcome' => ['heading' => 'Locked Title']],
        ), 'theme-s3');
        $affectedIds = array_column($cand3->impact->affectedPages, 'nodeId');
        self::assertContains($first, $affectedIds);
        self::assertContains($second, $affectedIds);
    }

    public function test_audit_seo_operation_reads_manifest_documents_in_constant_sql_count(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $manager = $this->app->make(PublicationManager::class);
        $audit = $this->app->make(AuditSeoOperation::class);

        $first = $this->createPageWithHeading($scope, $staff, 'seo-p1', 'Заголовок 1', 'seo-p1-1');
        $manager->publishChanges($scope, $staff, new ChangeSet(null, [$first => ['ru' => 1]], release: 'r1', canonicalDomain: 'main.example.test'), 'seo-r1');

        DB::connection()->flushQueryLog();
        DB::enableQueryLog();
        $res1 = $audit->handle($scope);
        $sql1 = count(DB::getQueryLog());
        DB::disableQueryLog();

        self::assertSame(1, $res1['pagesAudited']);
        self::assertSame(1, $res1['issuesCount']); // missing_description
        self::assertSame('missing_description', $res1['issues'][0]['code']);

        $revisions = [$first => ['ru' => 1]];
        for ($i = 2; $i <= 12; $i++) {
            $slug = 'seo-p'.$i;
            $node = $this->createPageWithHeading($scope, $staff, $slug, 'Заголовок '.$i, $slug.'-1');
            $revisions[$node] = ['ru' => 1];
        }
        $manager->publishChanges($scope, $staff, new ChangeSet(1, $revisions, release: 'r1', canonicalDomain: 'main.example.test'), 'seo-r2');

        DB::connection()->flushQueryLog();
        DB::enableQueryLog();
        $res12 = $audit->handle($scope);
        $sql12 = count(DB::getQueryLog());
        DB::disableQueryLog();

        self::assertSame(12, $res12['pagesAudited']);
        self::assertSame(12, $res12['issuesCount']);
        self::assertSame($sql1, $sql12);
        self::assertLessThanOrEqual(6, $sql12);
    }

    public function test_cold_resolve_page_reads_shared_sections_in_constant_sql_count(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $manager = $this->app->make(PublicationManager::class);
        $save = $this->app->make(SaveDraft::class);
        $seal = $this->app->make(SealRevision::class);
        $documents = new DocumentManager(DB::connection());

        $createSection = static function (string $handle, string $heading) use ($documents, $scope, $save, $seal, $staff): string {
            $documents->create($scope, new NewDocument($handle, NodeKind::Section, 'ru', $handle, $handle));
            $initial = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($scope, $handle, 'ru'), 0, null, new SectionBody(['heading' => $heading, 'text' => 'Body']));
            $draft = $save->handle($scope, $staff, new DraftPatch($handle, 'ru', 0, 'r1', 'seed-'.$handle, []), $initial);
            $seal->handle($scope, $staff, new SealRequest($handle, 'ru', $draft->version));

            return $handle;
        };

        $sec1 = $createSection('cold-sec-1', 'Section 1');
        $page = $this->createPageWithHeading($scope, $staff, 'cold-page', 'Home', 'cold-page-1');
        $manager->publishChanges($scope, $staff, new ChangeSet(null, [$page => ['ru' => 1], $sec1 => ['ru' => 1]], release: 'r1', canonicalDomain: 'main.example.test'), 'cold-r1');

        $resolver1 = new ResolvePage(
            releases: $this->app->make(ReleaseRepository::class),
            authorizer: $this->app->make(PublicationAuthorizer::class),
            documentRows: $this->app->make(DocumentRepository::class),
            registry: $this->app->make(BlockRegistry::class),
        );
        DB::connection()->flushQueryLog();
        DB::enableQueryLog();
        $view1 = $resolver1->handle($scope, null, new PageRequest('/cold-page', 'main.example.test'));
        $sql1 = count(DB::getQueryLog());
        DB::disableQueryLog();
        self::assertSame(200, $view1->status);

        $revisions = [$page => ['ru' => 1], $sec1 => ['ru' => 1]];
        for ($i = 2; $i <= 8; $i++) {
            $sec = $createSection('cold-sec-'.$i, 'Section '.$i);
            $revisions[$sec] = ['ru' => 1];
        }
        $manager->publishChanges($scope, $staff, new ChangeSet(1, $revisions, release: 'r1', canonicalDomain: 'main.example.test'), 'cold-r2');

        $resolver8 = new ResolvePage(
            releases: $this->app->make(ReleaseRepository::class),
            authorizer: $this->app->make(PublicationAuthorizer::class),
            documentRows: $this->app->make(DocumentRepository::class),
            registry: $this->app->make(BlockRegistry::class),
        );
        DB::connection()->flushQueryLog();
        DB::enableQueryLog();
        $view8 = $resolver8->handle($scope, null, new PageRequest('/cold-page', 'main.example.test'));
        $sql8 = count(DB::getQueryLog());
        DB::disableQueryLog();
        self::assertSame(200, $view8->status);
        self::assertSame($sql1, $sql8);
    }
}
