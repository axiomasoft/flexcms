<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\Search\PublishedPageSearch;
use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\GuestPrincipal;
use Flex\Content\CreatePage;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Forms\Data\FormEntry;
use Flex\Forms\Data\NewForm;
use Flex\Forms\FormsRepository;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Messaging\Contracts\DurableMessagePublisher;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Data\EventConsumerDescriptor;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\EventConsumerRegistry;
use Flex\Foundation\Messaging\Internal\BrokerPublisherConsumer;
use Flex\Identity\Models\StaffUser;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Notifications\Inbox\Contracts\NotificationPolicy;
use Flex\Notifications\Inbox\Data\NotificationAction;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationSubject;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Events\IndexPublishedPagesConsumer;
use Flex\Publication\Events\WarmPublishedPage;
use Flex\Publication\PrepareRelease;
use Flex\Publication\PublishRelease;
use Flex\Publication\Search\PublishedPageSearchService;
use Flex\Search\Data\ScopedSearchDocument;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\CompilesCmsBlocks;
use Tests\Support\ReleaseProbe;
use Tests\Support\TestEnvironment;

/**
 * End-to-end assembled-app tests for T-04 (multi-consumer outbox delivery,
 * publication warming & search indexing, flex:events:work, flex:doctor reporting)
 * and R-24 (transactional form submission outbox delivery) over real PostgreSQL 17.
 */
final class AssembledOutboxDeliveryTest extends AssembledAppTestCase
{
    use CompilesCmsBlocks;

    private const string EPOCH = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $directory = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    protected function additionalProviders(): array
    {
        // Enable the real optional composition before the module and error registries freeze.
        return array_values(array_diff(
            Compositions::providersFor(Edition::Cms, Capability::Search),
            Compositions::providersFor(Edition::Cms),
        ));
    }

    protected function configureAssembledApplication(Repository $config): void
    {
        if (getenv('FLEX_HTTP_PROBE') === '1') {
            $config->set('publication.page_cache_store', 'file');
            $config->set('cache.stores.file.path', '/tmp/flex-probe/pages');
        }
    }

    protected function setUp(): void
    {
        if (getenv('FLEX_HTTP_PROBE') === '1') {
            $this->appSchema = 'assembled_probe_'.bin2hex(random_bytes(8));
        }
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_outbox_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->directory = sys_get_temp_dir().'/flex-outbox-assembled-'.bin2hex(random_bytes(6));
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
            $root.'/core/notifications/database/migrations/tenant',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
            $root.'/packages/forms/database/migrations',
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

        DB::table('site_bindings')->insert([
            'installation_id' => $this->installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $this->siteId,
            'host' => 'main.example.test',
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => now(),
        ]);

        $this->app->singleton(NotificationPolicy::class, static fn (): NotificationPolicy => new class implements NotificationPolicy
        {
            public function allows(NotificationContext $context, NotificationAction $action, NotificationSubject $subject): bool
            {
                return true;
            }
        });

        $this->enterSite($this->siteId);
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

    public function test_publishing_page_warms_cache_and_indexes_search_via_events_worker(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $probe = getenv('FLEX_HTTP_PROBE') === '1' ? new ReleaseProbe((int) getenv('FLEX_HTTP_PAGES')) : null;
        $pageCount = $probe->pages ?? 2;
        $nodeId = $this->createPageWithHeading($scope, $staff, 'welcome', 'Добро пожаловать в FlexCMS', 't04-p1');

        $revisions = [$nodeId => ['ru' => 1]];
        for ($i = 2; $i <= $pageCount; $i++) {
            $extra = $this->createPageWithHeading($scope, $staff, "guide-$i", "Путеводитель $i", "probe-$i");
            $revisions[$extra] = ['ru' => 1];
        }
        $probe?->finish('author');

        self::assertTrue($this->app->bound(PublishedPageSearch::class));
        $projection = $this->app->make(PublishedPageSearch::class);
        self::assertSame([], iterator_to_array($projection->documents($scope), false), 'Drafts must remain invisible.');

        $probe?->start();
        $cand = $this->app->make(PrepareRelease::class)->handle(
            $scope,
            $staff,
            new ChangeSet(null, $revisions, theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            't04-session-1',
        );
        $probe?->finish('prepare');
        self::assertSame([], $cand->manifest->sharedDocumentIds);
        $probe?->start();
        $receipt = $this->app->make(PublishRelease::class)->handle($scope, $staff, PublishInput::fromCandidate($cand, 't04-pub-1'));
        $probe?->finish('publish');
        self::assertSame(1, $receipt->releaseNo);

        self::assertSame(
            'pending',
            DB::table('sys_outbox_events')->where('event_id', $receipt->eventId)->value('status'),
        );

        // Scheduler registers flex:events:work --once every minute.
        $scheduled = $this->app->make(Schedule::class)->events();
        $matches = array_filter(
            $scheduled,
            static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'flex:events:work --once') && $event->expression === '* * * * *',
        );
        self::assertNotEmpty($matches, 'Expected flex:events:work --once to be scheduled every minute.');

        $probe?->start();
        DB::enableQueryLog();
        try {
            $exit = Artisan::call('flex:events:work', ['--once' => true, '--json' => true]);
            $workerQueries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $probe?->finish('outbox');
        foreach ($workerQueries as $sql) {
            self::assertStringNotContainsString('sys_api_webhook', $sql, 'Disabled webhooks capability must emit zero SQL.');
        }
        $out = trim(Artisan::output());
        self::assertSame(Command::SUCCESS, $exit, $out);
        /** @var array{ok: bool, claimed: int, sent: int, failed: int} $summary */
        $summary = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($summary['ok']);
        self::assertSame(1, $summary['sent']);
        self::assertSame(0, $summary['failed']);

        self::assertSame(
            'sent',
            DB::table('sys_outbox_events')->where('event_id', $receipt->eventId)->value('status'),
        );

        $receipts = DB::table('sys_outbox_receipts')
            ->where('event_id', $receipt->eventId)
            ->orderBy('consumer')
            ->pluck('consumer')
            ->all();
        self::assertSame([
            IndexPublishedPagesConsumer::CONSUMER_NAME,
            WarmPublishedPage::CONSUMER_NAME,
        ], $receipts);
        $registeredConsumers = array_column($this->app->make(EventConsumerRegistry::class)->all(), 'consumer');
        self::assertNotContains('flexcms/webhooks:fanout', $registeredConsumers);

        if ($probe instanceof ReleaseProbe) {
            $probe->export();
            // Keep the isolated fixture alive while independent FPM processes serve the published page.
            file_put_contents('/tmp/flex-probe/fixture.json', json_encode([
                'directory' => $this->directory, 'installation' => $this->installationId, 'schema' => $this->appSchema,
                'postgres' => DB::selectOne("SELECT current_setting('server_version') AS version, current_setting('shared_buffers') AS buffers, current_setting('work_mem') AS work_mem"),
            ], JSON_THROW_ON_ERROR));
            $deadline = time() + 120;
            while (! is_file('/tmp/flex-probe/done')) {
                self::assertLessThan($deadline, time(), 'HTTP probe timed out');
                usleep(100000);
            }
        }

        // A receipt only proves delivery. The first HTML request must already be a hit.
        $url = 'https://main.example.test/welcome';
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeaderMissing('ETag');
        $this->app['auth']->forgetGuards();
        DB::enableQueryLog();
        try {
            $response = $this->get($url)->assertOk()->assertSee('Добро пожаловать в FlexCMS');
            $etag = $response->headers->get('ETag');
            self::assertNotNull($etag);
            $this->get($url)->assertOk()->assertSee('Добро пожаловать в FlexCMS')->assertHeader('ETag', $etag);
            $this->get($url, ['If-None-Match' => $etag])->assertStatus(304);
            $queries = array_column(DB::getQueryLog(), 'query');
            self::assertCount(6, $queries, implode("\n", $queries));
            foreach ($queries as $i => $sql) {
                self::assertStringContainsString($i % 2 === 0 ? 'site_bindings' : 'pub_release_heads', $sql);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $cache = $this->app->make(PageCache::class);
        $searchKey = PublishedPageSearchService::indexCacheKey($scope, 1, 'ru');
        self::assertIsArray($cache->get($searchKey));

        $hits = $this->app->make(PublishedPageSearchService::class)->search($scope, 'FlexCMS', 'ru');
        self::assertCount(1, $hits);
        self::assertSame($nodeId, $hits[0]['nodeId']);

        $documents = iterator_to_array($projection->documents($scope, 'ru'), false);
        if ($pageCount > 1) {
            self::assertCount($pageCount, $documents);
            $documents = array_values(array_filter($documents, static fn (ScopedSearchDocument $document): bool => $document->id === $nodeId.':ru'));
        }
        self::assertCount(1, $documents);
        self::assertInstanceOf(ScopedSearchDocument::class, $documents[0]);
        self::assertSame($nodeId.':ru', $documents[0]->id);
        self::assertSame($this->siteId, $documents[0]->scopeId);
        self::assertSame('ru', $documents[0]->locale);
        self::assertSame('public', $documents[0]->visibility);
        self::assertSame($receipt->releaseNo, $documents[0]->payload['releaseNo']);
        self::assertSame($hits[0]['nodeId'], $documents[0]->payload['nodeId']);
        self::assertSame([], iterator_to_array($projection->documents($scope, 'en'), false));
    }

    public function test_multi_consumer_fanout_retries_only_failed_consumer_inside_event_context(): void
    {
        $scope = $this->app->make(ExecutionContext::class);

        $healthyConsumer = new class($this->app->make(TenantContextResolver::class)) implements OutboxEventConsumer
        {
            public int $runs = 0;

            /** @var list<string> */
            public array $seenSites = [];

            public function __construct(
                private readonly TenantContextResolver $resolver,
            ) {}

            public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
            {
                $this->runs++;
                $this->seenSites[] = $context->scope->scopeId.':'.$this->resolver->current()->account->id;
            }
        };

        $flakyConsumer = new class($this->app->make(TenantContextResolver::class)) implements OutboxEventConsumer
        {
            public int $runs = 0;

            public bool $shouldFail = true;

            /** @var list<string> */
            public array $seenSites = [];

            public function __construct(
                private readonly TenantContextResolver $resolver,
            ) {}

            public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
            {
                $this->runs++;
                $this->seenSites[] = $context->scope->scopeId.':'.$this->resolver->current()->account->id;
                if ($this->shouldFail) {
                    throw new RuntimeException('transient_consumer_failure');
                }
            }
        };

        $this->app->instance($healthyConsumer::class, $healthyConsumer);
        $this->app->instance($flakyConsumer::class, $flakyConsumer);

        $registry = $this->app->make(EventConsumerRegistry::class);
        $registry->register(new EventConsumerDescriptor('flexcms/publication', 'test:healthy', 'test.fanout', 1, $healthyConsumer::class));
        $registry->register(new EventConsumerDescriptor('flexcms/publication', 'test:flaky', 'test.fanout', 1, $flakyConsumer::class));

        $eventId = $this->publishTestEvent($scope, 'test.fanout', 1);

        // Pass 1: healthy succeeds and gets receipt; flaky fails -> event remains pending.
        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true, '--json' => true]));
        self::assertSame(1, $healthyConsumer->runs);
        self::assertSame(1, $flakyConsumer->runs);
        self::assertSame('pending', DB::table('sys_outbox_events')->where('event_id', $eventId)->value('status'));
        self::assertSame(
            ['test:healthy'],
            DB::table('sys_outbox_receipts')->where('event_id', $eventId)->pluck('consumer')->all(),
        );
        self::assertSame([$this->siteId.':'.$this->installationId], $healthyConsumer->seenSites);
        self::assertSame([$this->siteId.':'.$this->installationId], $flakyConsumer->seenSites);

        // Pass 2: make event immediately due again; healthy is skipped via receipt, flaky retries and succeeds.
        $flakyConsumer->shouldFail = false;
        DB::table('sys_outbox_events')
            ->where('event_id', $eventId)
            ->update(['available_at' => DB::raw('pg_catalog.clock_timestamp()')]);

        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true, '--json' => true]));
        self::assertSame(1, $healthyConsumer->runs);
        self::assertSame(2, $flakyConsumer->runs);
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $eventId)->value('status'));
        self::assertSame(
            ['test:flaky', 'test:healthy'],
            DB::table('sys_outbox_receipts')->where('event_id', $eventId)->orderBy('consumer')->pluck('consumer')->all(),
        );
    }

    public function test_unsubscribed_event_is_acked_and_exhausted_event_fails_doctor(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $unsubId = $this->publishTestEvent($scope, 'test.unsubscribed', 1);

        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true]));
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $unsubId)->value('status'));

        $failingConsumer = new class implements OutboxEventConsumer
        {
            public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
            {
                throw new RuntimeException('permanent_failure');
            }
        };
        $this->app->instance($failingConsumer::class, $failingConsumer);
        $this->app->make(EventConsumerRegistry::class)->register(
            new EventConsumerDescriptor('flexcms/publication', 'test:always_fail', 'test.exhaust', 1, $failingConsumer::class),
        );

        $maxAttempts = $this->app->make(CoreOptions::class)->messagingMaxAttempts;
        $exhaustId = $this->publishTestEvent($scope, 'test.exhaust', 1);
        DB::table('sys_outbox_events')
            ->where('event_id', $exhaustId)
            ->update(['attempts' => $maxAttempts - 1]);

        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true]));
        self::assertSame('failed', DB::table('sys_outbox_events')->where('event_id', $exhaustId)->value('status'));

        $doctorExit = Artisan::call('flex:doctor', ['--json' => true]);
        self::assertSame(Command::FAILURE, $doctorExit);
        /** @var array{ok: bool, errors: list<string>, failedOutboxEvents: int} $report */
        $report = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($report['ok']);
        self::assertSame(1, $report['failedOutboxEvents']);
        self::assertNotEmpty(array_filter($report['errors'], static fn (string $err): bool => str_starts_with($err, 'outbox_failed_events:')));
    }

    public function test_form_submission_delivers_notification_via_outbox_once_across_replay(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->createStaff();
        $forms = $this->app->make(FormsRepository::class);

        $forms->createForm($scope, new NewForm(
            handle: 'contact',
            title: 'Contact',
            schemaJson: [
                'fields' => [
                    'email' => ['type' => 'email', 'required' => true, 'maxLength' => 254],
                    'message' => ['type' => 'string', 'required' => true, 'maxLength' => 2000],
                ],
            ],
            notifyConfig: [
                'recipients' => [['kind' => 'user', 'id' => $staff->id]],
                'channels' => ['in_app'],
            ],
        ));

        $submit = $this->app->make(SubmitFormOperation::class);
        $opCtx = OperationContext::full(GuestPrincipal::instance(), $scope->scope, 'ru', 'web');
        $senderHash = hash('sha256', 'assembled-visitor');
        $payload = ['email' => 'guest@example.test', 'message' => 'Hello via outbox'];

        // Submission commits row + outbox event atomically; no notification exists yet.
        $res = $submit->handle($scope, $opCtx, new FormEntry('contact', $payload, 't04-form-1', $senderHash));
        self::assertFalse($res->replayed);
        self::assertSame($res->submissionId, $res->outboxEventId);
        self::assertSame(1, DB::table('frm_submissions')->count());
        self::assertSame(1, DB::table('sys_outbox_events')->where('event_type', 'forms.submission.received')->count());
        self::assertSame(0, DB::table('ntf_notifications')->count());

        // Replay does not insert a second outbox row.
        $replay = $submit->handle($scope, $opCtx, new FormEntry('contact', $payload, 't04-form-1', $senderHash));
        self::assertTrue($replay->replayed);
        self::assertSame(1, DB::table('sys_outbox_events')->where('event_type', 'forms.submission.received')->count());

        // Worker delivers notification exactly once.
        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true, '--json' => true]));
        $row = DB::table('sys_outbox_events')->where('event_id', $res->submissionId)->first();
        self::assertSame(1, DB::table('ntf_notifications')->count(), 'Outbox row: '.json_encode($row));
        self::assertSame('sent', $row->status ?? null);

        // Re-running worker does not duplicate notification.
        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true]));
        self::assertSame(1, DB::table('ntf_notifications')->count());
    }

    private function publishTestEvent(ExecutionContext $scope, string $eventType, int $version): string
    {
        $eventId = (string) Str::uuid7();
        $payload = [
            '_context' => $scope->toScalarProjection(),
            '_eventVersion' => $version,
            'installationId' => $scope->installationId,
            'siteId' => $scope->scope->scopeId,
            'restoreEpoch' => $scope->restoreEpoch,
        ];
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        $envelope = new EventEnvelope(
            eventId: $eventId,
            eventType: $eventType,
            schemaVersion: $version,
            occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            producerCell: 'test',
            routingScope: 'intra_account',
            accountId: $scope->tenantId,
            scopeId: $scope->scope->scopeId,
            originScopeType: 'site',
            originScopeId: $scope->scope->scopeId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'test:'.$eventId,
            orderingSeq: 1,
            revision: 0,
            payloadSha256: JcsDigest::ofCanonical($canonical)->value,
            traceparent: null,
            causationId: null,
            correlationId: $eventId,
            payload: $payload,
        );

        DB::transaction(function () use ($envelope): void {
            $this->app->make(EventPublisherInterface::class)->publish(DB::connection(), $envelope);
        });

        return $eventId;
    }

    private function grantPublisherStaff(): StaffUser
    {
        $staff = $this->createStaff();
        $azg = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $siteScope = AssignmentScopeRef::of('site', $this->siteId);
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

    public function test_corrupt_context_event_fails_alone_without_blocking_sibling_event(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $badId = (string) Str::uuid7();
        $badPayload = [
            '_context' => ['siteId' => 'mismatched'] + $scope->toScalarProjection(),
            '_eventVersion' => 1,
            'installationId' => $scope->installationId,
            'siteId' => 'other-site',
            'restoreEpoch' => $scope->restoreEpoch,
        ];
        $badCanonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $badPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        DB::transaction(function () use ($scope, $badId, $badPayload, $badCanonical): void {
            $this->app->make(EventPublisherInterface::class)->publish(DB::connection(), new EventEnvelope(
                eventId: $badId,
                eventType: 'forms.submission.received',
                schemaVersion: 1,
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                producerCell: 'test',
                routingScope: 'intra_account',
                accountId: $scope->tenantId,
                scopeId: $scope->scope->scopeId,
                originScopeType: 'site',
                originScopeId: $scope->scope->scopeId,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'bad:'.$badId,
                orderingSeq: 1,
                revision: 0,
                payloadSha256: JcsDigest::ofCanonical($badCanonical)->value,
                traceparent: null,
                causationId: null,
                correlationId: $badId,
                payload: $badPayload,
            ));
        });
        $goodId = $this->publishTestEvent($scope, 'test.unsubscribed', 1);

        $exit = Artisan::call('flex:events:work', ['--once' => true, '--json' => true]);
        self::assertSame(Command::SUCCESS, $exit, Artisan::output());
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $goodId)->value('status'));
        self::assertSame(1, (int) DB::table('sys_outbox_events')->where('event_id', $badId)->value('attempts'));
        self::assertNotNull(DB::table('sys_outbox_events')->where('event_id', $badId)->value('last_error'));
    }

    public function test_flat_event_without_context_rejects_mismatched_site_id(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $badId = (string) Str::uuid7();
        $badPayload = [
            '_eventVersion' => 1,
            'installationId' => $scope->installationId,
            'siteId' => '01950000-0000-7000-8000-00000000ffff',
            'restoreEpoch' => $scope->restoreEpoch,
        ];
        $badCanonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $badPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        DB::transaction(function () use ($scope, $badId, $badPayload, $badCanonical): void {
            $this->app->make(EventPublisherInterface::class)->publish(DB::connection(), new EventEnvelope(
                eventId: $badId,
                eventType: 'forms.submission.received',
                schemaVersion: 1,
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                producerCell: 'test',
                routingScope: 'intra_account',
                accountId: $scope->tenantId,
                scopeId: $scope->scope->scopeId,
                originScopeType: 'site',
                originScopeId: $scope->scope->scopeId,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'flat-bad:'.$badId,
                orderingSeq: 1,
                revision: 0,
                payloadSha256: JcsDigest::ofCanonical($badCanonical)->value,
                traceparent: null,
                causationId: null,
                correlationId: $badId,
                payload: $badPayload,
            ));
        });

        $exit = Artisan::call('flex:events:work', ['--once' => true, '--json' => true]);
        self::assertSame(Command::SUCCESS, $exit, Artisan::output());
        self::assertSame(1, (int) DB::table('sys_outbox_events')->where('event_id', $badId)->value('attempts'));
        self::assertNotNull(DB::table('sys_outbox_events')->where('event_id', $badId)->value('last_error'));
    }

    public function test_stale_epoch_event_does_not_reach_broker_publisher(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $published = [];
        $broker = new class($published) implements DurableMessagePublisher
        {
            /** @param list<MessageEnvelope> $published */
            public function __construct(private array &$published) {}

            public function publish(MessageEnvelope $message): void
            {
                $this->published[] = $message;
            }
        };
        $this->app->instance(DurableMessagePublisher::class, $broker);
        $this->app->make(EventConsumerRegistry::class)->register(new EventConsumerDescriptor(
            module: 'flexcms/foundation',
            consumer: BrokerPublisherConsumer::CONSUMER_NAME,
            event: '*',
            version: 0,
            handler: BrokerPublisherConsumer::class,
        ));

        $staleEpoch = str_repeat('9', 64);
        $staleId = (string) Str::uuid7();
        $stalePayload = [
            '_context' => ['restoreEpoch' => $staleEpoch] + $scope->toScalarProjection(),
            '_eventVersion' => 1,
            'installationId' => $scope->installationId,
            'siteId' => $scope->scope->scopeId,
            'restoreEpoch' => $staleEpoch,
        ];
        $staleCanonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $stalePayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        $freshId = (string) Str::uuid7();
        $freshPayload = [
            '_context' => $scope->toScalarProjection(),
            '_eventVersion' => 1,
            'installationId' => $scope->installationId,
            'siteId' => $scope->scope->scopeId,
            'restoreEpoch' => $scope->restoreEpoch,
        ];
        $freshCanonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $freshPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        DB::transaction(function () use ($scope, $staleId, $stalePayload, $staleCanonical, $freshId, $freshPayload, $freshCanonical): void {
            $publisher = $this->app->make(EventPublisherInterface::class);
            $publisher->publish(DB::connection(), new EventEnvelope(
                eventId: $staleId,
                eventType: 'test.broker.epoch',
                schemaVersion: 1,
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                producerCell: 'test',
                routingScope: 'intra_account',
                accountId: $scope->tenantId,
                scopeId: $scope->scope->scopeId,
                originScopeType: 'site',
                originScopeId: $scope->scope->scopeId,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'stale-epoch:'.$staleId,
                orderingSeq: 1,
                revision: 0,
                payloadSha256: JcsDigest::ofCanonical($staleCanonical)->value,
                traceparent: null,
                causationId: null,
                correlationId: $staleId,
                payload: $stalePayload,
            ));
            $publisher->publish(DB::connection(), new EventEnvelope(
                eventId: $freshId,
                eventType: 'test.broker.epoch',
                schemaVersion: 1,
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                producerCell: 'test',
                routingScope: 'intra_account',
                accountId: $scope->tenantId,
                scopeId: $scope->scope->scopeId,
                originScopeType: 'site',
                originScopeId: $scope->scope->scopeId,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'fresh-epoch:'.$freshId,
                orderingSeq: 1,
                revision: 0,
                payloadSha256: JcsDigest::ofCanonical($freshCanonical)->value,
                traceparent: null,
                causationId: null,
                correlationId: $freshId,
                payload: $freshPayload,
            ));
        });

        $exit = Artisan::call('flex:events:work', ['--once' => true, '--json' => true]);
        self::assertSame(Command::SUCCESS, $exit, Artisan::output());
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $staleId)->value('status'));
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $freshId)->value('status'));
        self::assertSame(0, DB::table('sys_outbox_events')->whereIn('event_id', [$staleId, $freshId])->whereNotNull('last_error')->count());
        self::assertCount(1, $published, 'Broker publisher must emit only the fresh-epoch event and skip stale-epoch events.');
        self::assertSame($freshId, $published[0]->messageId);
        self::assertTrue(DB::table('sys_outbox_receipts')->where('event_id', $freshId)->where('consumer', BrokerPublisherConsumer::CONSUMER_NAME)->exists());
    }
}
