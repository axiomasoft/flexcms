<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery;

use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Exceptions\ScopeStale;
use CoreX\Context\Laravel\DatabaseScopeControl;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\ImageUse as ContentImageUse;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Installation\PlanInstall;
use FlexCMS\Delivery\Recovery\Data\OperatorApproval;
use FlexCMS\Delivery\Recovery\Data\RecoveryIntent;
use FlexCMS\Delivery\Recovery\Data\RestoreEvidence;
use FlexCMS\Delivery\Recovery\Data\RestrictionIntent;
use FlexCMS\Delivery\Recovery\MediaRestrictionJournalAdapter;
use FlexCMS\Delivery\Recovery\ReadInstallationMarker;
use FlexCMS\Delivery\Recovery\ReconcileRecovery;
use FlexCMS\Delivery\Recovery\RecoverRoute;
use FlexCMS\Delivery\Recovery\RecoveryException;
use FlexCMS\Delivery\Recovery\RecoveryReadiness;
use FlexCMS\Delivery\Recovery\ReplayRestrictions;
use FlexCMS\Delivery\Recovery\RestrictionJournal;
use FlexCMS\Delivery\Recovery\RotateRestoreEpoch;
use FlexCMS\Delivery\Recovery\VerifyOutcomes;
use FlexCMS\Delivery\Recovery\VerifyRestoredSet;
use FlexCMS\Delivery\Release\CheckCompatibility;
use FlexCMS\Delivery\Release\Data\PointerState;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Release\ProbeRelease;
use FlexCMS\Delivery\Release\ReconcileRelease;
use FlexCMS\Delivery\Release\RefreshProcesses;
use FlexCMS\Delivery\Release\ReleaseException;
use FlexCMS\Delivery\Release\ReleaseJournal;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\SequenceDecision;
use FlexCMS\Delivery\Trust\Data\SequenceFloor;
use FlexCMS\Delivery\Trust\SequenceGuard;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Extensions\ReadGrant;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal as MediaJournalContract;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Queue\PrepareSiteWork;
use FlexCMS\Sites\Queue\RunSiteWork;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Events\DeliveryException;
use FlexStore\Storefront\Events\OrderPlacedConsumer;
use FlexStore\Storefront\Events\OutboxDispatcher;
use FlexStore\Storefront\Events\SignedExchange;
use FlexStore\Storefront\Queries\ReadOrder;
use FlexStore\Storefront\Tests\SeedsStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\PreviousClient\Clients\NMinusOne;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\TestReleasePackager;
use Tests\Support\ReceiptReceiver\Inbox;
use Tests\Support\ReceiptReceiver\ReceiverRouter;
use Tests\Support\ReceiptReceiver\Signer;
use Tests\Support\RetryTimeline;
use ZipArchive;

require_once dirname(__DIR__, 3).'/packages/storefront/tests/SeedsStorefront.php';
require_once dirname(__DIR__).'/Publication/PublicationTestCase.php';
require_once dirname(__DIR__, 2).'/Support/RetryTimeline.php';
require_once dirname(__DIR__, 2).'/PreviousClient/Clients/NMinusOne.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/TestReleasePackager.php';
if (!class_exists(\FlexCMS\Delivery\Release\WriteBarrier::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    \FlexCMS\Release\LocalAutoload::register(dirname(__DIR__, 3));
}
if (!class_exists(\Tests\Support\ReceiptReceiver\Inbox::class)) {
    foreach (['VerifiedEvent', 'ReceiverReceipt', 'ReceiverConflictException', 'Inbox', 'Signer', 'EventEndpoint', 'ReceiptEndpoint', 'ReceiverRouter'] as $receiverClass) {
        require_once dirname(__DIR__, 2).'/Support/ReceiptReceiver/'.$receiverClass.'.php';
    }
}

/**
 * T18 Release & Recovery Verification Suite (C1/C2/C3/C4/C6/C7/C8/C9/C10, J7->J8, N05, N15):
 * 1. Prerequisite J7 C6 parity across HTML, API v1, and N-1 client on g44/g45/g46 before B0.
 * 2. Stand A: b1-studio-1 -> b2-studio-1 -> Order #2 -> change-57/58 (use-8) -> b3-studio-1 failure
 *    (with interrupts before & after switch) -> autonomous EmergencySwitch rollback to b2-studio-1 on current DB.
 * 3. Stand B: Isolated recovery from B0+WAL boundary, CoreX close/drain/reopen (1->2->3->4),
 *    new 64-hex restoreEpoch e2 (crash-resumed), late restriction replay 56->58 (idempotent double replay),
 *    N05 offline seal, N15 stale e1 response (+40s) + GET-only reconciliation in e2, operator approval gate,
 *    and post-recovery business & old-job checks.
 * 4. Negative controls (WAL gap, missing/corrupt object, tampered tree byte, truncated/unconfirmed journal,
 *    N15 receipt_mismatch & blocked_missing_order, incompatible N-1 writer DDL, stale PID, invalid/reused epoch,
 *    unresolved scope tickets, non-independent control cluster).
 * 5. Physical PG17 PITR verification (real pg_basebackup + WAL archive + recovery_target_lsn + WAL gap probe).
 */
final class ReleaseRecoveryTest extends PublicationTestCase
{
    use SeedsStorefront;

    private const array SEED_TESTS = [
        'testStandAReleaseLifecycleRollbackAndOrdersPreserved',
        'testStandBIsolatedRecoveryReplayN05N15AndOperatorGate',
        'testNegativeControlsAndFailureGates',
    ];

    private const string PANEL = 'https://a.test/admin/extensions';
    private const string CAPTION = 'Покажите номер заказа при выдаче';
    private const string DRAFT_CANARY = 'd8-closed-draft-canary';
    private const string KEY_ID = 'test-store-s1-v1';
    private const string SOURCE = 'i1/s1/retail';
    private const string SCOPE_REF = 's1';
    private const string RECEIVER_ID = 'test-receiver-1';
    private const string SEND_SECRET = 't18-send-secret-9e1a3b7c2d4f8a60';
    private const string REPLY_SECRET = 't18-reply-secret-4c8d1f5e7a2b9031';
    private const string JOURNAL_SECRET = 't18-c10-journal-hmac-secret-0123456789abcdef';
    private const string BASE_RESTRICTION_DIGEST = '63ab2c3adb6ac05866b694f86a7056d5bd6847e2ce02823f0923195bbc0730db';

    private RestrictionJournal $externalJournal;
    private PublisherKeyring $keys;
    private ?Process $receiverProc = null;
    private string $receiverUrl = '';
    private string $faultFile = '';
    private ?Inbox $receiverInbox = null;
    private string $receiverPgHost = '';
    private int $receiverPgPort = 5432;
    private string $receiverPgDb = '';
    /** @var list<string> */
    private array $symlinks = [];
    /** @var list<Process> */
    private array $managedProcesses = [];

    protected function configureRestrictionJournal(): void
    {
        // PublicationBindings must reopen the same authenticated checkpoint after every scope reset.
        $directory = $this->workDir.'/external-c10-journal';
        $this->externalJournal = new RestrictionJournal($directory, self::JOURNAL_SECRET);
        $base = $this->externalJournal->seedBase(self::INSTALL, $this->siteA->physical->restoreEpoch, 56, self::BASE_RESTRICTION_DIGEST);
        DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update([
            'restriction_position' => $base->position,
            'restriction_digest' => $base->digest,
        ]);
        config(['media_restrictions' => [
            'installation_id' => self::INSTALL,
            'directory' => $directory,
            'secret' => self::JOURNAL_SECRET,
        ]]);
        self::assertInstanceOf(MediaRestrictionJournalAdapter::class, app(MediaJournalContract::class));
    }

    protected function setUp(): void
    {
        parent::setUp();
        app(SchemaMigrator::class)->migrateSets(['flexcms/extensions:tenant'], 'pgsql');
        $this->keys = PublisherKeyring::deterministicTestFixture();

        file_put_contents($this->workDir.'/trust.json', json_encode($this->keys->trustRoots()->toArray(), JSON_THROW_ON_ERROR));
        mkdir($this->workDir.'/ext-catalog', 0700);
        mkdir($this->workDir.'/ext-private', 0700);
        putenv('FLEXCMS_EXTENSION_STORAGE='.$this->workDir.'/ext-private');
        putenv('FLEXCMS_EXTENSION_CATALOG='.$this->workDir.'/ext-catalog');
        putenv('FLEXCMS_EXTENSION_TRUST='.$this->workDir.'/trust.json');

        if ($this->profile === 'store') {
            $this->receiverPgHost = (string) (getenv('T16_RECEIVER_PG_HOST') ?: getenv('T02_PG_APP_B_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1');
            $this->receiverPgPort = (int) (getenv('T16_RECEIVER_PG_PORT') ?: 5432);
            $this->receiverPgDb = (string) (getenv('T16_RECEIVER_PG_DB') ?: 't02_receiver');

            $this->receiverInbox = Inbox::connectPgsql(
                $this->receiverPgHost,
                $this->receiverPgPort,
                $this->receiverPgDb,
                (string) (getenv('T16_RECEIVER_PG_USER') ?: 'postgres'),
                (string) (getenv('T16_RECEIVER_PG_PASS') ?: 'postgres'),
            );
            $this->receiverInbox->reset((string) (getenv('FLEXCMS_DISPOSABLE_DB_MARKER') ?: 't02_'));

            $this->faultFile = $this->workDir.'/receiver-faults.json';
            $this->setReceiverFaults([]);
            $this->startReceiverServer();
            $this->configureReceiver(enabled: true, paused: false);
        }
    }

    protected function tearDown(): void
    {
        foreach (['STORAGE', 'CATALOG', 'TRUST'] as $k) {
            putenv('FLEXCMS_EXTENSION_'.$k);
        }
        putenv(WriteBarrier::ENV_BARRIER_FILE);
        foreach ($this->managedProcesses as $proc) {
            if ($proc->isRunning()) {
                $proc->stop(2);
            }
        }
        $this->managedProcesses = [];
        if ($this->receiverProc !== null) {
            if ($this->receiverProc->isRunning()) {
                $this->receiverProc->stop(2);
            }
            $this->receiverProc = null;
        }
        $this->receiverInbox = null;
        foreach ($this->symlinks as $link) {
            if (is_link($link)) {
                @unlink($link);
            }
        }
        $this->symlinks = [];
        parent::tearDown();
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $sources = [
            new BlockPackageSource(
                ModuleManifest::make(HandlerPolicy::MODULE)->components([\FlexCMS\Extensions\Blocks\Notice\Definition::class]),
                $this->repoRoot.'/packages/extensions',
                'FlexCMS\\Extensions\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]),
                $this->repoRoot.'/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/packages/studio-pickup',
                'Studio\\Pickup\\Blocks\\',
            ),
        ];

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        return (new CompileBlocks())->handle(new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: 'studio',
            sources: $sources,
            themes: [$this->repoRoot.'/themes/agency', $this->repoRoot.'/themes/showcase'],
            projects: ['s1' => $this->repoRoot.'/projects/s1', self::SITE_A => $this->repoRoot.'/projects/s1'],
            allowedRoots: [
                $this->repoRoot.'/packages/extensions',
                $this->repoRoot.'/packages/content',
                $this->repoRoot.'/packages/studio-pickup',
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
        ));
    }

    /**
     * 1) Prerequisite from T17 (T18.md): Complete J7 C6 check comparing HTML, HTTP API v1,
     *    and independent N-1 client across g44, g45, and g46 BEFORE B0.
     */
    public function testJ7HtmlApiV1AndNMinusOneParityBeforeB0(): void
    {
        $history = $this->runJ7GenerationsAndCompareChannels();

        self::assertSame(44, $history['g44']['generation']);
        self::assertSame(45, $history['g45']['generation']);
        self::assertSame(46, $history['g46']['generation']);
        self::assertSame($history['g44']['htmlSha256'], $history['g46']['htmlSha256']);
        self::assertSame('ok', $history['g44']['noticeBlockStatus']);
        self::assertSame('unavailable', $history['g45']['noticeBlockStatus']);
        self::assertSame('ok', $history['g46']['noticeBlockStatus']);
        self::assertSame($history['g44']['nMinusOneOptional'], $history['g45']['nMinusOneOptional']);
        self::assertSame($history['g44']['nMinusOneOptional'], $history['g46']['nMinusOneOptional']);
        self::assertSame($history['g44']['nMinusOneRequired'], $history['g46']['nMinusOneRequired']);

        $this->writeEvidence("J7-c6-parity-{$this->profile}.json", json_encode($history, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->assertCleanScopeTickets();
    }

    /**
     * 2) Stand A (Experience A): b1-studio-1 -> b2-studio-1 -> Order #2 -> change-57/58 (use-8) ->
     *    b3-studio-1 readiness failure (with interrupts before & after switch) -> autonomous EmergencySwitch rollback
     *    to b2-studio-1 on the CURRENT DB without `down`, B0 restore, or epoch rotation.
     */
    public function testStandAReleaseLifecycleRollbackAndOrdersPreserved(): void
    {
        // Prepare common pre-B0 history: g46 (with purchased block + studio pickup), closed d8, media grants use-8 & use-9, Order #1.
        $j7 = $this->runJ7GenerationsAndCompareChannels(includeMediaAndPoints: true);
        $use8Grant = $j7['use8Grant'];
        $use9Grant = $j7['use9Grant'];
        $d8HashBefore = $j7['d8Hash'];

        $order1 = null;
        $event1 = null;
        $receipt1 = null;
        $demoRefs = null;
        $t0 = RetryTimeline::databaseNow();

        if ($this->profile === 'store') {
            $demoRefs = $this->installDemo();
            // The release barrier must see no idle installer transactions.
            app(PlanInstall::class)->release();
            $flow1 = $this->prepareQuotedOrder();
            $p1 = $this->apiPostOrder($flow1['guest'], $flow1['token'], $flow1['confirmBody'], (string) Str::uuid())->assertStatus(201)->json();
            $order1 = (string) $p1['orderId'];
            $event1 = (string) DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$order1)->value('event_id');
            $t0 = RetryTimeline::forEvent($event1, $t0);
            $this->setReceiverFaults(['fixedNow' => $t0->getTimestamp()]);
            $relay1 = app(OutboxDispatcher::class)->relay(10, $t0);
            self::assertSame(1, $relay1['delivered']);
            $receipt1 = (string) $relay1['outcomes'][0]['receiptId'];
            self::assertSame(1, $this->receiverInbox->counts()['effects']);
        }

        $epoch1 = (string) DB::table('dlv_installations')->where('installation_id', self::INSTALL)->value('restore_epoch');
        self::assertSame(56, $this->externalJournal->checkpoint(self::INSTALL)->position);

        // Build real signed release pairs: (b1, b1-studio-1), (b2, b2-studio-1), (b3, b3-studio-1).
        $relRoot = $this->workDir.'/stand-a-releases';
        $b1Pair = $this->buildStudioReleasePair($relRoot, 'b1', 'b1-studio-1', 1, 101, [1, 2], [1, 2]);
        $b2Pair = $this->buildStudioReleasePair($relRoot, 'b2', 'b2-studio-1', 2, 102, [1, 2], [1, 2]);
        $b3Pair = $this->buildStudioReleasePair($relRoot, 'b3', 'b3-studio-1', 3, 103, [1, 2], [1, 2]);

        $currentLink = $relRoot.'/current';
        symlink($b1Pair['treeDir'], $currentLink);
        $this->symlinks[] = $currentLink;

        // 10:00 B0 checkpoint: capture real PG17 startLSN, timeline, entitlement sequence, and V0 media state.
        $startLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
        $timeline = (int) DB::selectOne('SELECT timeline_id FROM pg_control_checkpoint()')->timeline_id;
        self::assertGreaterThanOrEqual(1, $timeline);
        $this->get('https://a.test/media/'.$use8Grant->id.'/v'.$use8Grant->version)->assertStatus(200);
        $this->get('https://a.test/media/'.$use9Grant->id.'/v'.$use9Grant->version)->assertStatus(200);

        // Monotonic sequence tracking across b1 -> b2 -> b3 -> b2 rollback.
        $seqGuard = new SequenceGuard();
        $studioStream = 'release:studio-test:'.$this->profile;
        $studioFloor = new SequenceFloor($studioStream, 101, $b1Pair['studioManifestDigest']);
        $b2SeqDecision = $seqGuard->compare($studioFloor, $studioStream, 102, $b2Pair['studioManifestDigest']);
        self::assertSame(SequenceDecision::STATUS_NEW, $b2SeqDecision->status);
        $studioFloor = $b2SeqDecision->nextFloor;

        // 10:03 Apply compatible b2-studio-1 on base b2 with real PG writer probes & real OS process reload.
        $reconciler = new ReconcileRelease();
        $countActiveTx = static fn (): int => (int) DB::selectOne(
            "SELECT count(*) AS cnt FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND state IN ('active', 'idle in transaction', 'idle in transaction (aborted)')"
        )->cnt;
        $activeWorkers = [];
        $countActiveWorkers = static function () use (&$activeWorkers): int {
            $running = 0;
            foreach ($activeWorkers as $w) {
                if ($w->isRunning()) {
                    ++$running;
                }
            }

            return $running;
        };
        $previousPids = [];
        $reloader = function (PointerState $p) use (&$previousPids): array {
            foreach ($this->managedProcesses as $oldProc) {
                if ($oldProc->isRunning()) {
                    $oldProc->stop(2);
                }
            }
            $this->managedProcesses = [];

            $processes = [];
            foreach (['fpm', 'worker'] as $role) {
                $proc = new Process([
                    PHP_BINARY,
                    '-r',
                    'echo json_encode(["pid"=>getmypid(),"releaseId"=>basename((string) realpath($argv[1]))])."\n"; flush(); fgets(STDIN);',
                    $p->currentLink,
                ]);
                $proc->setInput('');
                $proc->start();
                $deadline = microtime(true) + 5.0;
                $line = '';
                while (microtime(true) < $deadline) {
                    $out = $proc->getOutput();
                    if (str_contains($out, "\n")) {
                        $line = trim($out);
                        break;
                    }
                    usleep(10_000);
                }
                $info = json_decode($line, true);
                self::assertIsArray($info, 'Reloaded process must report pid and releaseId from switched current symlink');
                $pid = (int) ($info['pid'] ?? 0);
                self::assertGreaterThan(0, $pid);
                self::assertNotContains($pid, $previousPids, 'Reloaded process must have a fresh OS PID');
                $processes[] = [
                    'pid' => $pid,
                    'role' => $role,
                    'releaseId' => (string) ($info['releaseId'] ?? ''),
                ];
                $this->managedProcesses[] = $proc;
            }
            $previousPids = array_column($processes, 'pid');

            return [
                'cachesCleared' => true,
                'processes' => $processes,
            ];
        };
        $healthyProbes = fn (PointerState $p): array => [
            'code_version' => $p->releaseId === basename($p->targetPath),
            'schema_version' => DB::table('migrations')->count() > 0,
            'public_route' => $this->get('https://a.test/delivery')->getStatusCode() === 200,
            'api_v1' => $this->get('https://a.test/api/v1/page?path=/delivery')->getStatusCode() === 200,
            'd8_hidden' => !str_contains($this->get('https://a.test/delivery')->getContent(), self::DRAFT_CANARY),
        ];

        $b2Intent = $this->makeReleaseIntent(
            opId: 'op-b1-to-b2',
            prev: $b1Pair,
            target: $b2Pair,
            targetSchemaVersion: 2,
            currentLink: $currentLink,
            relRoot: $relRoot,
            now: $t0->modify('+3 minutes'),
        );
        // Verify active worker counter reflects a real running OS worker and blocks pause until it exits.
        $standAWorker = new Process([PHP_BINARY, '-r', 'echo "ready\n"; flush(); sleep(30);']);
        $standAWorker->start();
        $workerDeadline = microtime(true) + 5.0;
        while (microtime(true) < $workerDeadline && ! str_contains($standAWorker->getOutput(), 'ready')) {
            usleep(10_000);
        }
        $activeWorkers[] = $standAWorker;
        self::assertSame(1, $countActiveWorkers(), 'Stand A active worker counter must reflect running worker');
        $blockedByWorker = (new WriteBarrier())->pause($b2Intent, $countActiveTx, $countActiveWorkers);
        self::assertFalse($blockedByWorker->paused);
        self::assertSame(1, $blockedByWorker->activeWorkers);
        self::assertSame('active_workers_remaining', $blockedByWorker->reasonCode);
        $standAWorker->stop(2);
        self::assertSame(0, $countActiveWorkers(), 'Stand A active worker counter must drop to 0 once worker exits');

        putenv(WriteBarrier::ENV_BARRIER_FILE.'='.$b2Intent->barrierFile);
        $writeBlockedDuringB2 = false;
        $b2Report = $reconciler->handle(
            intent: $b2Intent,
            applySchema: function () use (&$writeBlockedDuringB2, $b2Intent, $epoch1): void {
                // Verify real HTTP write path, direct write gate, and CLI writer (`flex:extensions:run --once`) are blocked while barrier is active!
                $blockedHttp = $this->post('https://a.test/api/v1/orders', []);
                self::assertSame(503, $blockedHttp->getStatusCode());
                self::assertSame('active', $blockedHttp->headers->get('X-Write-Barrier'));
                try {
                    (new WriteBarrier())->assertWritable($b2Intent->barrierFile);
                    self::fail('WriteBarrier::assertWritable must reject writes while barrier is active');
                } catch (ReleaseException $e) {
                    self::assertSame('write_barrier_active', $e->reasonCode);
                }

                // CLI writer check (T18-R1-01): pending ext_requests row MUST NOT be claimed or modified while barrier is active!
                $probeOpKey = 't18-barrier-cli-probe';
                $probeSubject = (string) Str::uuid();
                $probeHash = hash('sha256', 't18-barrier-cli-probe');
                DB::table('ext_requests')->insert([
                    'installation_id' => self::INSTALL,
                    'site_id' => self::SITE_A,
                    'action' => 'install',
                    'operation_key' => $probeOpKey,
                    'subject_id' => $probeSubject,
                    'package_id' => 'pickup.barrier-probe',
                    'grant_id' => 'g-barrier-probe',
                    'digest' => $probeHash,
                    'release_id' => 'b1-studio-1',
                    'member_version' => 1,
                    'history' => json_encode(['requested'], JSON_THROW_ON_ERROR),
                    'desired_version' => '1.0.0',
                    'expected_version' => 0,
                    'input_hash' => $probeHash,
                    'stage' => 'requested',
                    'restore_epoch' => $epoch1,
                    'lease_no' => 0,
                    'lease_owner' => null,
                    'lease_until' => null,
                    'available_at' => DB::raw('clock_timestamp()'),
                ]);
                try {
                    $cliProc = $this->extensionWorker($b2Intent->barrierFile);
                    $cliProc->run();
                    self::assertFalse($cliProc->isSuccessful(), 'flex:extensions:run --once must fail while write barrier is active');
                    $row = DB::table('ext_requests')
                        ->where('installation_id', self::INSTALL)
                        ->where('site_id', self::SITE_A)
                        ->where('action', 'install')
                        ->where('operation_key', $probeOpKey)
                        ->first();
                    self::assertNotNull($row);
                    self::assertSame('requested', $row->stage);
                    self::assertSame(0, (int) $row->lease_no);
                    self::assertNull($row->lease_owner);
                    self::assertSame(['requested'], json_decode((string) $row->history, true, flags: JSON_THROW_ON_ERROR));
                } finally {
                    DB::table('ext_requests')
                        ->where('installation_id', self::INSTALL)
                        ->where('site_id', self::SITE_A)
                        ->where('action', 'install')
                        ->where('operation_key', $probeOpKey)
                        ->delete();
                }

                $writeBlockedDuringB2 = true;

                // Compatible C3 additive schema check (no destructive DDL; N-1 can still read & write).
                DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update([
                    'desired_release' => 'b2-studio-1',
                    'active_release' => 'b2-studio-1',
                ]);
            },
            reloadProcesses: $reloader,
            runProbes: $healthyProbes,
            countActiveTx: $countActiveTx,
            countActiveWorkers: $countActiveWorkers,
        );
        self::assertTrue($writeBlockedDuringB2);
        self::assertSame('ready', $b2Report->status);
        self::assertSame('b2-studio-1', $b2Report->activeReleaseId);
        self::assertFalse((new WriteBarrier())->isPaused($b2Intent->barrierFile));
        self::assertFalse((new WriteBarrier())->isWriteBlocked($b2Intent->barrierFile));

        // 10:06-10:07 Receive +1 stock, place Order #2, simulate lost receiver reply after Receiver commits R2, mark WAL boundary.
        $order2 = null;
        $event2 = null;
        $receipt2 = null;
        $secondOrderCommitLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
        if ($this->profile === 'store' && $demoRefs !== null) {
            Inventory::stock()->receive(new ReceiveStock(
                new StockItemId($demoRefs->item),
                new LocationId($demoRefs->location),
                1,
                't18-restock-order-2',
            ));
            $flow2 = $this->prepareQuotedOrder();
            $p2 = $this->apiPostOrder($flow2['guest'], $flow2['token'], $flow2['confirmBody'], (string) Str::uuid())->assertStatus(201)->json();
            $order2 = (string) $p2['orderId'];
            $event2 = (string) DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$order2)->value('event_id');
            $secondOrderCommitLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;

            // Receiver records Effect #2 (R2) and drops response -> local outbox remains undelivered!
            $t1007 = RetryTimeline::forEvent($event2, $t0->modify('+7 minutes'));
            $this->setReceiverFaults(['dropAfterCommit' => true, 'fixedNow' => $t1007->getTimestamp()]);
            $relay2 = app(OutboxDispatcher::class)->relay(10, $t1007);
            self::assertSame(0, $relay2['delivered']);
            self::assertSame(1, $relay2['deferred']);
            self::assertNull(DB::table('cmz_outbox_messages')->where('event_id', $event2)->value('delivered_at'));
            self::assertSame(2, $this->receiverInbox->counts()['effects']);
        }
        $targetLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
        DB::selectOne('SELECT pg_switch_wal()');
        $archivedThroughLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
        $lsnOk = DB::selectOne(
            'SELECT (?::pg_lsn <= ?::pg_lsn AND ?::pg_lsn <= ?::pg_lsn AND ?::pg_lsn <= ?::pg_lsn) AS ok',
            [$startLsn, $secondOrderCommitLsn, $secondOrderCommitLsn, $targetLsn, $targetLsn, $archivedThroughLsn],
        );
        self::assertTrue((bool) $lsnOk->ok, 'PG pg_lsn ordering invariant failed');

        // 10:09 Separate branch: aborted between intent and confirm STILL blocks access!
        $abortJournal = new RestrictionJournal($this->workDir.'/abort-branch-journal', self::JOURNAL_SECRET);
        $abortJournal->seedBase(self::INSTALL, $epoch1, 56, self::BASE_RESTRICTION_DIGEST);
        $abortJournal->begin(new RestrictionIntent(
            installationId: self::INSTALL,
            restoreEpoch: $epoch1,
            changeId: 'change-abort-57',
            siteId: self::SITE_A,
            owner: 'media-publication',
            objectRef: 'use:use-8',
            action: 'revoke',
            recordedAt: '2026-12-16T10:09:00Z',
        ));
        self::assertFalse($abortJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'));

        // Real 10:09 two-phase restriction change-57 (pos 57 intent -> local RevokeGrant -> pos 58 confirmed).
        $pos57 = $this->asPublisherA(fn () => app(RevokeGrant::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new GrantRef($use8Grant->id, $use8Grant->version),
            'change-57',
        ));
        self::assertSame(57, $pos57);
        $cp58 = $this->externalJournal->checkpoint(self::INSTALL);
        self::assertSame(58, $cp58->position);
        self::assertSame(58, (int) DB::table('dlv_installations')->where('installation_id', self::INSTALL)->value('restriction_position'));

        // Late read on former URL: 410 on own site (a.test), 404 on foreign site (b.test); use-9 still 200!
        $this->get('https://a.test/media/'.$use8Grant->id.'/v'.$use8Grant->version)->assertStatus(410);
        $this->get('https://b.test/media/'.$use8Grant->id.'/v'.$use8Grant->version)->assertStatus(404);
        $this->get('https://a.test/media/'.$use9Grant->id.'/v'.$use9Grant->version)->assertStatus(200);

        // 10:11 Introduce defective b3-studio-1: test interrupts before_switch & after_switch, then readiness failure!
        $b3SeqDecision = $seqGuard->compare($studioFloor, $studioStream, 103, $b3Pair['studioManifestDigest']);
        self::assertSame(SequenceDecision::STATUS_NEW, $b3SeqDecision->status);
        $studioFloor = $b3SeqDecision->nextFloor;

        $b3Intent = $this->makeReleaseIntent(
            opId: 'op-b2-to-b3',
            prev: $b2Pair,
            target: $b3Pair,
            targetSchemaVersion: 2,
            currentLink: $currentLink,
            relRoot: $relRoot,
            now: $t0->modify('+11 minutes'),
        );
        $pauseStartedAt = microtime(true);
        putenv(WriteBarrier::ENV_BARRIER_FILE.'='.$b3Intent->barrierFile);

        // Run 1: interrupt BEFORE current switch.
        try {
            $reconciler->handle($b3Intent, static fn () => null, $reloader, $healthyProbes, countActiveTx: $countActiveTx, countActiveWorkers: $countActiveWorkers, interruptAt: 'before_switch');
            self::fail('Expected interrupt before_switch');
        } catch (ReleaseException $e) {
            self::assertSame('interrupted_before_switch', $e->reasonCode);
        }
        $prog1 = (new ReleaseJournal())->read($b3Intent->operationId, $b3Intent->journalDir, $currentLink);
        self::assertFalse($prog1->switched);
        self::assertSame('b2-studio-1', $prog1->actualPointer->releaseId);
        self::assertTrue((new WriteBarrier())->isPaused($b3Intent->barrierFile));

        // Run 2: resume, interrupt AFTER current switch (before readiness).
        try {
            $reconciler->handle($b3Intent, static fn () => null, $reloader, $healthyProbes, countActiveTx: $countActiveTx, countActiveWorkers: $countActiveWorkers, interruptAt: 'after_switch');
            self::fail('Expected interrupt after_switch');
        } catch (ReleaseException $e) {
            self::assertSame('interrupted_after_switch', $e->reasonCode);
        }
        $prog2 = (new ReleaseJournal())->read($b3Intent->operationId, $b3Intent->journalDir, $currentLink);
        self::assertTrue($prog2->switched);
        self::assertSame('b3-studio-1', $prog2->actualPointer->releaseId);
        self::assertTrue((new WriteBarrier())->isPaused($b3Intent->barrierFile));

        // Run 3: resume and fail closed readiness probe on b3-studio-1 -> traffic stays CLOSED!
        $b3Failed = $reconciler->handle(
            intent: $b3Intent,
            applySchema: static fn () => null,
            reloadProcesses: $reloader,
            runProbes: static fn (): array => ['code_version' => true, 'health_boot' => false],
            countActiveTx: $countActiveTx,
            countActiveWorkers: $countActiveWorkers,
        );
        self::assertSame('readiness_failed', $b3Failed->status);
        self::assertSame('probe_failed_health_boot', $b3Failed->reasonCode);
        self::assertNotNull($b3Failed->fallback);
        self::assertTrue((new WriteBarrier())->isPaused($b3Intent->barrierFile));
        self::assertSame(503, $this->post('https://a.test/api/v1/orders', [])->getStatusCode());

        // Experience A: Autonomous EmergencySwitch::restore back to b2-studio-1 on CURRENT DB!
        $rollback = $reconciler->rollbackWithEmergencySwitch(
            failedIntent: $b3Intent,
            fallback: $b3Failed->fallback,
            compat: $b3Failed->compatibility,
            reloadProcesses: $reloader,
            runProbes: $healthyProbes,
            pauseStartedAt: $pauseStartedAt,
        );
        self::assertSame('rolled_back_ready', $rollback->status);
        self::assertTrue($rollback->rolledBack);
        self::assertSame('b2-studio-1', $rollback->activeReleaseId);
        self::assertSame(realpath($b2Pair['treeDir']), readlink($currentLink));
        self::assertFalse((new WriteBarrier())->isPaused($b3Intent->barrierFile));
        self::assertLessThan(120.0, $rollback->writePauseSeconds);

        // Verify NO epoch rotation, NO control transition, NO sequence floor regression on Stand A!
        self::assertSame($epoch1, (string) DB::table('dlv_installations')->where('installation_id', self::INSTALL)->value('restore_epoch'));
        self::assertSame(1, (int) DB::connection('control')->table('corex_scope_routes')->where('account_id', self::ACCOUNT)->value('control_revision'));
        self::assertSame(SequenceDecision::STATUS_REGRESSION, $seqGuard->compare($studioFloor, $studioStream, 102, $b2Pair['studioManifestDigest'])->status);

        // Reconcile Order #2 via signed GET (0 POSTs!) on Stand A, and verify both orders + g46 + d8 + use-8 410/404.
        if ($this->profile === 'store' && $order1 !== null && $order2 !== null && $event2 !== null) {
            $t1012 = $t1007->modify('+5 minutes');
            $this->setReceiverFaults(['fixedNow' => $t1012->getTimestamp()]);
            $postsBefore = $this->receiverInbox->counts()['postRequests'];
            $rec2 = app(OutboxDispatcher::class)->reconcile($event2, $order2, $t1012);
            self::assertSame('delivered', $rec2['status']);
            $receipt2 = (string) $rec2['receiptId'];
            self::assertSame($postsBefore, $this->receiverInbox->counts()['postRequests']);
            self::assertSame(2, $this->receiverInbox->counts()['effects']);
            self::assertSame(2, DB::table('cmz_orders')->count());
            self::assertSame(0, DB::table('cmz_outbox_messages')->where('type', OrderPlacedConsumer::EVENT_TYPE)->whereNull('delivered_at')->count());
            // Verify previous code (b2-studio-1) on current DB reads both orders cleanly.
            $o1View = $this->asAdminA(fn () => app(ReadOrder::class)->handle($this->siteA, Viewer::authenticated($this->siteA), new \Commerz\Sales\Orders\Data\OrderId($order1)));
            $o2View = $this->asAdminA(fn () => app(ReadOrder::class)->handle($this->siteA, Viewer::authenticated($this->siteA), new \Commerz\Sales\Orders\Data\OrderId($order2)));
            self::assertSame($order1, $o1View['orderId']);
            self::assertSame($order2, $o2View['orderId']);
        }

        // Verify purchased block on g46, closed d8 hidden from anonymous HTML/JSON, and use-8 still 410/404!
        $html = $this->get('https://a.test/delivery')->assertStatus(200)->assertSee(self::CAPTION)->getContent();
        self::assertStringNotContainsString(self::DRAFT_CANARY, $html);
        $api = $this->get('https://a.test/api/v1/page?path=/delivery')->assertStatus(200)->getContent();
        self::assertStringNotContainsString(self::DRAFT_CANARY, $api);
        $d8After = (new DocumentRows())->readDraft($this->siteA, new DocumentKey($this->siteA, 'promo', 'ru'));
        self::assertSame($d8HashBefore, $d8After->canonicalHash());
        $this->get('https://a.test/media/'.$use8Grant->id.'/v'.$use8Grant->version)->assertStatus(410);
        $this->get('https://b.test/media/'.$use8Grant->id.'/v'.$use8Grant->version)->assertStatus(404);

        $this->writeEvidence("stand-a-{$this->profile}.json", json_encode([
            'profile' => $this->profile,
            'retryTimeline' => $this->profile === 'store' ? [
                ['eventId' => $event1, 't0' => $t0->format('Y-m-d\TH:i:sP')],
                ['eventId' => $event2, 't0' => $t1007->format('Y-m-d\TH:i:sP')],
            ] : [],
            'journal' => ['b1-studio-1', 'b2-studio-1', 'b3-studio-1', 'b2-studio-1'],
            'writePauseSeconds' => $rollback->writePauseSeconds,
            'restoreEpoch' => $epoch1,
            'controlRevision' => 1,
            'restrictionPosition' => 58,
            'lsn' => compact('startLsn', 'secondOrderCommitLsn', 'targetLsn', 'archivedThroughLsn'),
            'orders' => array_values(array_filter([$order1, $order2])),
            'receipts' => array_values(array_filter([$receipt1, $receipt2])),
            'd8Hash' => $d8HashBefore,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->assertCleanScopeTickets();
    }

    /**
     * 3) Stand B (Experience B): Isolated recovery at 10:07 boundary, CoreX close/drain/reopen (1->2->3->4),
     *    stable 64-hex e2 epoch reservation & crash-resume, late restriction replay 56->58 (idempotent double replay),
     *    N05 offline seal, N15 stale e1 response (+40s) + GET-only reconciliation in e2, operator approval gate,
     *    live business probes (2 orders, g46, d8, use-8 410/404), and old e1 durable job rejection.
     */
    public function testStandBIsolatedRecoveryReplayN05N15AndOperatorGate(): void
    {
        $j7 = $this->runJ7GenerationsAndCompareChannels(includeMediaAndPoints: true);
        $use8Grant = $j7['use8Grant'];
        $use9Grant = $j7['use9Grant'];
        $d8HashBefore = $j7['d8Hash'];

        $epoch1 = (string) DB::table('dlv_installations')->where('installation_id', self::INSTALL)->value('restore_epoch');
        DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update([
            'desired_release' => 'b2-studio-1',
            'active_release' => 'b2-studio-1',
        ]);

        // Create a pre-recovery durable job from e1 BEFORE recovery so we can verify e2 rejects it!
        $this->asAdminA(function (): void {
            app(\CoreX\Access\Roles\RoleAdministration::class)->setScope(
                $this->editorRoleId,
                \FlexCMS\Sites\SitesModule::NODE,
                'edit',
                \CoreX\Access\Enums\Scope::Account,
            );
        });
        $oldJobPayload = $this->asEditorA(fn () => app(PrepareSiteWork::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            self::CONSUMER_DELIVERY,
            1,
            'Stale e1 title update',
        ));

        // Seed 2 orders in store profile: Order #1 delivered, Order #2 committed at receiver (R2) with lost response!
        $t0 = RetryTimeline::databaseNow();
        $t1007 = $t0->modify('+7 minutes');
        $order1 = null;
        $order2 = null;
        $event1 = null;
        $event2 = null;
        $capturedA1 = null;
        $attemptA1 = null;

        $startLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
        $secondOrderCommitLsn = $startLsn;

        if ($this->profile === 'store') {
            $demoRefs = $this->installDemo();
            app(PlanInstall::class)->release();
            $flow1 = $this->prepareQuotedOrder();
            $p1 = $this->apiPostOrder($flow1['guest'], $flow1['token'], $flow1['confirmBody'], (string) Str::uuid())->assertStatus(201)->json();
            $order1 = (string) $p1['orderId'];
            $event1 = (string) DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$order1)->value('event_id');
            $t0 = RetryTimeline::forEvent($event1, $t0);
            $this->setReceiverFaults(['fixedNow' => $t0->getTimestamp()]);
            self::assertSame(1, app(OutboxDispatcher::class)->relay(10, $t0)['delivered']);

            // Order #2 after B0:
            Inventory::stock()->receive(new ReceiveStock(
                new StockItemId($demoRefs->item),
                new LocationId($demoRefs->location),
                1,
                't18-stand-b-order-2',
            ));
            $flow2 = $this->prepareQuotedOrder();
            $p2 = $this->apiPostOrder($flow2['guest'], $flow2['token'], $flow2['confirmBody'], (string) Str::uuid())->assertStatus(201)->json();
            $order2 = (string) $p2['orderId'];
            $event2 = (string) DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$order2)->value('event_id');
            $secondOrderCommitLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;

            $t1007 = RetryTimeline::forEvent($event2, $t0->modify('+7 minutes'));

            // Capture valid HMAC response from A1 (e1) while Receiver commits R2, leaving local outbox UNDELIVERED!
            $consumer = app(OrderPlacedConsumer::class);
            $attemptA1 = $consumer->buildAttempt($event2, $order2, 1, $epoch1, $t1007);
            $signer = new Signer([
                self::KEY_ID => [
                    'source' => self::SOURCE, 'sendSecret' => self::SEND_SECRET,
                    'replySecret' => self::REPLY_SECRET, 'testMode' => true,
                ],
            ]);
            $router = new ReceiverRouter($this->receiverInbox, $signer, self::SOURCE, self::SCOPE_REF);
            $postSig = SignedExchange::sign(
                SignedExchange::signingString(
                    self::KEY_ID, 'POST', $attemptA1->canonicalPath, '-', $t1007->getTimestamp(),
                    $attemptA1->deliveryId, $attemptA1->attemptId, $attemptA1->eventSha256,
                ),
                self::SEND_SECRET,
            );
            $capturedA1 = $router->dispatch('POST', $attemptA1->canonicalPath, [
                'X-Key-Id' => self::KEY_ID, 'X-Timestamp' => (string) $t1007->getTimestamp(),
                'X-Delivery-Id' => $attemptA1->deliveryId, 'X-Attempt-Id' => $attemptA1->attemptId,
                'X-Signature' => $postSig,
            ], $attemptA1->rawBody, $t1007->getTimestamp());
            self::assertSame(201, $capturedA1['status']);
            self::assertNull(DB::table('cmz_outbox_messages')->where('event_id', $event2)->value('delivered_at'));
            self::assertSame(2, $this->receiverInbox->counts()['effects']);
        }

        // Capture WAL boundary at 10:07 BEFORE 10:09 restriction!
        $targetLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
        DB::selectOne('SELECT pg_switch_wal()');
        $archivedThroughLsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
        $timeline = (int) DB::selectOne('SELECT timeline_id FROM pg_control_checkpoint()')->timeline_id;

        // Build V1 immutable object snapshot (verified media derivatives + extension package) and b2-studio-1 tree.
        $relRoot = $this->workDir.'/stand-b-releases';
        $b2Pair = $this->buildStudioReleasePair($relRoot, 'b2', 'b2-studio-1', 2, 102, [1, 2], [1, 2]);
        $v1Dir = $this->workDir.'/v1-objects';
        mkdir($v1Dir, 0700, true);
        $v1Objects = [
            'ext/pickup.terms.json' => $this->copyIntoV1($this->workDir.'/ext-private/'.$j7['packageDigest'].'.json', $v1Dir.'/ext/pickup.terms.json'),
            'media/use-8.bin' => $this->writeV1Object($v1Dir.'/media/use-8.bin', 'v1-media-derivative-use-8'),
            'media/use-9.bin' => $this->writeV1Object($v1Dir.'/media/use-9.bin', 'v1-media-derivative-use-9'),
        ];

        // External C10 journal (OUTSIDE B0/target) has advanced to 57 (intent) + 58 (confirmed) for use-8!
        // Meanwhile, the restored Stand B DB is at 10:07 (pos 56, use-8 NOT yet revoked locally!).
        $extJournal = $this->externalJournal;
        $rec57 = $extJournal->begin(new RestrictionIntent(
            installationId: self::INSTALL,
            restoreEpoch: $epoch1,
            changeId: 'change-57',
            siteId: self::SITE_A,
            owner: 'media-publication',
            objectRef: 'use:use-8',
            action: 'revoke',
            recordedAt: '2026-12-16T10:09:00Z',
        ));
        $rec58 = $extJournal->confirm(new \FlexCMS\Delivery\Recovery\Data\RestrictionReceipt(
            installationId: self::INSTALL,
            restoreEpoch: $epoch1,
            changeId: 'change-57',
            siteId: self::SITE_A,
            owner: 'media-publication',
            objectRef: 'use:use-8',
            action: 'revoke',
            appliedPosition: $rec57->position,
            recordedAt: '2026-12-16T10:09:01Z',
            postconditionDigest: hash('sha256', 'stand-a-local-revocation-use-8'),
        ));
        self::assertSame(57, $rec57->position);
        self::assertSame(58, $rec58->position);
        $extCp58 = $extJournal->checkpoint(self::INSTALL);

        // Verify restored Stand B DB still has use-8 unrevoked locally before replay!
        self::assertNull(DB::table('mga_grants')->where('use_id', 'use-8')->value('revoked_at'));

        // Pause automatic sending before recovery reconciliation!
        if ($this->profile === 'store') {
            $this->configureReceiver(enabled: true, paused: true);
        }

        $appSysId = (string) DB::selectOne('SELECT system_identifier::text AS id FROM pg_control_system()')->id;
        $ctrlSysId = (string) DB::connection('control')->selectOne('SELECT system_identifier::text AS id FROM pg_control_system()')->id;
        self::assertNotSame($appSysId, $ctrlSysId);

        $recoveryIntent = new RecoveryIntent(
            operationId: 'op-j8-stand-b',
            installationId: self::INSTALL,
            accountId: self::ACCOUNT,
            product: $this->profile === 'store' ? 'flexstore' : 'flexcms',
            profile: $this->profile,
            backupId: 'B0',
            releaseId: 'b2-studio-1',
            manifestPath: $b2Pair['studioManifestPath'],
            baseManifestPath: $b2Pair['baseManifestPath'],
            releaseTreeDir: $b2Pair['treeDir'],
            expectedSchemaPlanDigest: $b2Pair['schemaPlanDigest'],
            expectedEntitlementSequence: 7,
            startLsn: $startLsn,
            secondOrderCommitLsn: $secondOrderCommitLsn,
            targetLsn: $targetLsn,
            archivedThroughLsn: $archivedThroughLsn,
            expectedTimeline: $timeline,
            objectStoreRoot: $v1Dir,
            expectedObjects: $v1Objects,
            trustRoots: $this->keys->trustRoots(),
            platform: $this->currentPlatform(),
            now: $t0->modify('+20 minutes'),
            reservationFile: $this->workDir.'/stand-b-epoch-reservation.json',
        );

        $evidence = new RestoreEvidence(
            actualRestoredLsn: $targetLsn,
            actualTimeline: $timeline,
            walContinuous: true,
            appClusterSystemId: $appSysId,
            controlClusterSystemId: $ctrlSysId,
            actualSchemaPlanDigest: $b2Pair['schemaPlanDigest'],
            actualEntitlementSequence: 7,
            restoredRestrictionPosition: 56,
            restoredRestrictionDigest: self::BASE_RESTRICTION_DIGEST,
            restoreEpochBefore: $epoch1,
        );

        $ownerHandlers = [
            'media-publication' => ReplayRestrictions::mediaPublicationHandler(),
            'extensions' => ReplayRestrictions::extensionsHandler(),
        ];

        $accountRef = new AccountRef(self::ACCOUNT, 'boxed', 'active', [], []);
        $reconciler = new ReconcileRecovery();

        // Step B1: Run with interrupt BEFORE reopen to verify crash-resume reuses the SAME reserved e2!
        try {
            $reconciler->handle(
                intent: $recoveryIntent,
                evidence: $evidence,
                restoredApp: DB::connection('pgsql'),
                control: app(DatabaseScopeControl::class),
                controlConnection: DB::connection('control'),
                account: $accountRef,
                expectedControlRevision: 1,
                journal: $extJournal,
                externalCheckpoint: $extCp58,
                ownerHandlers: $ownerHandlers,
                interruptAt: 'before_reopen',
            );
            self::fail('Expected interrupt before_reopen');
        } catch (RecoveryException $e) {
            self::assertSame('interrupted_before_reopen', $e->reasonCode);
        }

        // While stage='recovering' and control is 'closed', normal public traffic MUST be blocked!
        self::assertSame('recovering', DB::table('dlv_installations')->where('installation_id', self::INSTALL)->value('stage'));
        self::assertSame('closed', DB::connection('control')->table('corex_scope_routes')->where('account_id', self::ACCOUNT)->value('mode'));
        $reservedEpoch = (string) DB::table('dlv_installations')->where('installation_id', self::INSTALL)->value('restore_epoch');
        self::assertNotSame($epoch1, $reservedEpoch);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $reservedEpoch);
        $blockedResp = $this->get('https://a.test/delivery');
        self::assertContains($blockedResp->getStatusCode(), [403, 503]);
        self::assertStringNotContainsString(self::CAPTION, $blockedResp->getContent());

        // Step B2: Resume ReconcileRecovery (idempotent double replay + reopen rev 3->4 + N15 GET-only verification!).
        $tPlus40 = $t1007->modify('+40 seconds');
        $storeVerifier = function (RecoveryIntent $ri, \FlexCMS\Delivery\Recovery\Data\RouteEvidence $route) use ($order1, $order2, $event1, $event2, $attemptA1, $capturedA1, $tPlus40): array {
            $dispatcher = app(OutboxDispatcher::class);

            // N15 Step 2: Delayed valid HMAC response from A1 (e1, +40s) MUST be rejected with stale_epoch_response!
            try {
                $dispatcher->applyCapturedResponse(
                    $attemptA1,
                    'POST',
                    $capturedA1['status'],
                    $capturedA1['headers'],
                    $capturedA1['rawBody'],
                    $tPlus40,
                );
                self::fail('Expected stale_epoch_response for delayed e1 reply');
            } catch (DeliveryException $e) {
                self::assertSame('stale_epoch_response', $e->reasonCode);
            }

            // N15 Step 3: Operator GET-only reconciliation in e2 (0 POSTs!) while receiver is paused!
            $this->setReceiverFaults(['fixedNow' => $tPlus40->getTimestamp()]);
            $postsBefore = $this->receiverInbox->counts()['postRequests'];
            $rec1 = $dispatcher->reconcile($event1, $order1, $tPlus40);
            $rec2 = $dispatcher->reconcile($event2, $order2, $tPlus40);
            $postsAfter = $this->receiverInbox->counts()['postRequests'];
            self::assertSame('delivered', $rec2['status']);
            self::assertSame($route->restoreEpoch, $rec2['epoch']);
            self::assertSame(1, $rec2['casUpdated']);

            $localOrderIds = array_map('strval', DB::table('cmz_orders')->orderBy('id')->pluck('id')->all());
            $externalOrderIds = array_values(array_unique([$order1, $order2]));
            sort($externalOrderIds);

            return [
                'localOrderIds' => $localOrderIds,
                'externalOrderIds' => $externalOrderIds,
                'externalEffects' => $this->receiverInbox->counts()['effects'],
                'replayedPosts' => $postsAfter - $postsBefore,
                'reconciliations' => [$rec1, $rec2],
            ];
        };

        // Pass restored evidence with position=56 again to verify ReplayRestrictions double-replay idempotency!
        $report = $reconciler->handle(
            intent: $recoveryIntent,
            evidence: $evidence,
            restoredApp: DB::connection('pgsql'),
            control: app(DatabaseScopeControl::class),
            controlConnection: DB::connection('control'),
            account: $accountRef,
            expectedControlRevision: 1,
            journal: $extJournal,
            externalCheckpoint: $extCp58,
            ownerHandlers: $ownerHandlers,
            storeVerifier: $this->profile === 'store' ? $storeVerifier : null,
        );

        self::assertSame('CONTINUE_RECONCILIATION', $report->decision);
        self::assertFalse($report->trafficAllowed, 'ReconcileRecovery must NEVER open public traffic automatically');
        self::assertSame($reservedEpoch, $report->route->restoreEpoch, 'Resume must reuse the exact same reserved epoch e2');
        self::assertSame(4, $report->route->controlRevision);
        self::assertSame([$epoch1, $reservedEpoch], $report->route->usedEpochs);
        self::assertSame(0, $report->replay->ownerMutations, 'Second replay pass must be strictly idempotent');
        self::assertSame(58, $report->replay->toPosition);
        self::assertSame('restore-seal.v1', $report->restored->seal['format']);
        self::assertSame('offline', $report->restored->seal['portal']);
        self::assertLessThan(1800.0, $report->rtoSeconds);

        // Verify use-8 revoked locally on Stand B while use-9 is untouched!
        self::assertNotNull(DB::table('mga_grants')->where('use_id', 'use-8')->value('revoked_at'));
        self::assertNull(DB::table('mga_grants')->where('use_id', 'use-9')->value('revoked_at'));

        // Step B3: Operator approval gate (RecoveryReadiness).
        $readiness = new RecoveryReadiness();
        $blockedDecision = $readiness->assess($report, new OperatorApproval(
            approved: false,
            operatorId: '',
            operatorWaitSeconds: 4.5,
            previousOwnerRetired: true,
        ));
        self::assertFalse($blockedDecision->trafficAllowed);
        self::assertContains('operator_approval_required', $blockedDecision->blockingReasons);

        $approvedDecision = $readiness->assess($report, new OperatorApproval(
            approved: true,
            operatorId: 'ops-engineer-1',
            operatorWaitSeconds: 12.0,
            previousOwnerRetired: true,
            businessProbes: ['orders' => true, 'restrictions' => true, 'd8_hidden' => true],
        ));
        self::assertTrue($approvedDecision->trafficAllowed);
        self::assertSame('READY_TO_OPEN', $approvedDecision->decision);
        self::assertSame(12.0, $approvedDecision->operatorWaitSeconds);

        // Operator opens isolated Stand B stage='ready' (auto-send STILL paused!) and runs full live probes!
        DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update(['stage' => 'ready']);
        $this->siteA = app(\FlexCMS\Sites\ResolveSite::class)->handle(\FlexCMS\Sites\SiteInput::registered($this->siteA->key()));
        self::assertSame($reservedEpoch, $this->siteA->physical->restoreEpoch);
        self::assertSame($reservedEpoch, $extJournal->checkpoint(self::INSTALL)->restoreEpoch);

        // 1) Old e1 durable job MUST fail closed in e2!
        try {
            app(RunSiteWork::class)->handle($oldJobPayload);
            self::fail('Old e1 durable job must be rejected in e2');
        } catch (ScopeStale|ScopeContextMismatch|Denied) {
            self::assertTrue(true);
        }

        // 2) use-8 returns 410 on s1 and 404 on s2; use-9 still 200!
        $this->get('https://a.test/media/'.$use8Grant->id.'/v'.$use8Grant->version)->assertStatus(410);
        $this->get('https://b.test/media/'.$use8Grant->id.'/v'.$use8Grant->version)->assertStatus(404);
        $this->get('https://a.test/media/'.$use9Grant->id.'/v'.$use9Grant->version)->assertStatus(200);

        // 3) g46 HTML & API v1 show purchased block; closed d8 hidden from anonymous HTML/JSON!
        $html = $this->get('https://a.test/delivery')->assertStatus(200)->assertSee(self::CAPTION)->getContent();
        self::assertStringNotContainsString(self::DRAFT_CANARY, $html);
        $api = $this->get('https://a.test/api/v1/page?path=/delivery')->assertStatus(200)->getContent();
        self::assertStringNotContainsString(self::DRAFT_CANARY, $api);
        self::assertSame($d8HashBefore, (new DocumentRows())->readDraft($this->siteA, new DocumentKey($this->siteA, 'promo', 'ru'))->canonicalHash());

        // 4) Old e1 admin session MUST be rejected in e2 (oldSessionAccepted = false),
        //    and fresh e2 admin session reads both orders with 0 extra effects!
        if ($this->profile === 'store' && $order1 !== null && $order2 !== null) {
            try {
                $this->asAdminA(fn () => app(ReadOrder::class)->handle($this->siteA, Viewer::authenticated($this->siteA), new \Commerz\Sales\Orders\Data\OrderId($order1)));
                self::fail('Old e1 admin user/session must be rejected after e2 epoch rotation');
            } catch (Denied $e) {
                self::assertSame('membership', $e->getMessage());
            }
            $this->adminA = app(\FlexCMS\Sites\Auth\SiteUserProvider::class)->member($this->siteA, self::ADMIN, 1);
            self::assertSame(2, $this->receiverInbox->counts()['effects']);
            $o1 = $this->asAdminA(fn () => app(ReadOrder::class)->handle($this->siteA, Viewer::authenticated($this->siteA), new \Commerz\Sales\Orders\Data\OrderId($order1)));
            $o2 = $this->asAdminA(fn () => app(ReadOrder::class)->handle($this->siteA, Viewer::authenticated($this->siteA), new \Commerz\Sales\Orders\Data\OrderId($order2)));
            self::assertSame($order1, $o1['orderId']);
            self::assertSame($order2, $o2['orderId']);
        }

        $this->writeEvidence("stand-b-{$this->profile}.json", json_encode([
            'profile' => $this->profile,
            'retryTimeline' => $this->profile === 'store' ? [
                ['eventId' => $event1, 't0' => $t0->format('Y-m-d\TH:i:sP')],
                ['eventId' => $event2, 't0' => $t1007->format('Y-m-d\TH:i:sP')],
            ] : [],
            'restoreEpochFrom' => $epoch1,
            'restoreEpochTo' => $reservedEpoch,
            'controlRevision' => $report->route->controlRevision,
            'usedEpochs' => $report->route->usedEpochs,
            'rtoSeconds' => $report->rtoSeconds,
            'rpoWalBytes' => $report->rpoWalBytes,
            'operatorWaitSeconds' => $approvedDecision->operatorWaitSeconds,
            'restrictionPosition' => $report->replay->toPosition,
            'seal' => $report->restored->seal,
            'outcomes' => $this->profile === 'store' ? [
                'orders' => count($report->outcomes->localOrderIds),
                'externalEffects' => $report->outcomes->externalEffects,
                'missingOrders' => $report->outcomes->missingOrders,
                'replayedPosts' => $report->outcomes->replayedPosts,
            ] : ['profile' => 'cms'],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->assertCleanScopeTickets();
    }

    /**
     * 4) Negative & Control Probes (N & X): WAL gap, missing/corrupt V1 object, tampered release tree,
     *    truncated/unconfirmed restriction journal, stale epoch, N15 receipt_mismatch & blocked_missing_order,
     *    incompatible N-1 writer DDL, stale PID, invalid/reused CoreX epoch, unresolved scope tickets.
     */
    public function testNegativeControlsAndFailureGates(): void
    {
        $t0 = new DateTimeImmutable('2026-12-16T10:15:00Z', new DateTimeZone('UTC'));
        $relRoot = $this->workDir.'/neg-releases';
        $b2Pair = $this->buildStudioReleasePair($relRoot, 'b2', 'b2-studio-1', 2, 102, [1, 3], [1, 2]);
        $b3Incompat = $this->buildStudioReleasePair($relRoot, 'b3', 'b3-studio-1', 3, 103, [2, 3], [2, 3]);
        $currentLink = $relRoot.'/current';
        symlink($b2Pair['treeDir'], $currentLink);
        $this->symlinks[] = $currentLink;

        // N1: Incompatible N-1 writer DDL (target schemaVersion=3 outside b2 writeRange [1, 2]) blocks switch!
        $incompatIntent = $this->makeReleaseIntent('op-incompat', $b2Pair, $b3Incompat, 3, $currentLink, $relRoot, $t0);
        $compat = (new CheckCompatibility())->assess($incompatIntent);
        self::assertFalse($compat->compatible);
        self::assertSame('incompatible_n_minus_1_writer', $compat->reasonCode);
        $blockedRel = (new ReconcileRelease())->handle(
            $incompatIntent,
            static fn () => self::fail('Incompatible DDL must never execute'),
            static fn () => ['cachesCleared' => true, 'processes' => []],
            static fn () => ['ok' => true],
        );
        self::assertSame('blocked_incompatible', $blockedRel->status);
        self::assertSame(realpath($b2Pair['treeDir']), readlink($currentLink));

        // N1b (T18-R1-01): WriteBarrier fail-closed checks: missing probes, active writers/workers, HTTP & worker write rejection, corrupt barrier!
        $b3Compat = $this->buildStudioReleasePair($relRoot, 'b3-compat', 'b3-compat-1', 3, 104, [1, 2], [1, 2]);
        $barrierIntent = $this->makeReleaseIntent('op-barrier-neg', $b2Pair, $b3Compat, 2, $currentLink, $relRoot, $t0);
        putenv(WriteBarrier::ENV_BARRIER_FILE.'='.$barrierIntent->barrierFile);

        // Missing writer probes MUST fail closed (never default to 0)!
        $missingProbesReport = (new ReconcileRelease())->handle(
            $barrierIntent,
            static fn () => self::fail('Schema must not apply without confirmed writer probes'),
            static fn () => ['cachesCleared' => true, 'processes' => []],
            static fn () => ['ok' => true],
        );
        self::assertSame('blocked_active_writers', $missingProbesReport->status);
        self::assertSame('missing_active_transaction_probe', $missingProbesReport->reasonCode);
        self::assertSame(realpath($b2Pair['treeDir']), readlink($currentLink));

        // Active transaction remaining MUST block switch!
        $activeTxReport = (new ReconcileRelease())->handle(
            $barrierIntent,
            static fn () => self::fail('Schema must not apply with active transactions'),
            static fn () => ['cachesCleared' => true, 'processes' => []],
            static fn () => ['ok' => true],
            countActiveTx: static fn (): int => 1,
            countActiveWorkers: static fn (): int => 0,
        );
        self::assertSame('blocked_active_writers', $activeTxReport->status);
        self::assertSame('active_transactions_remaining', $activeTxReport->reasonCode);
        self::assertSame(realpath($b2Pair['treeDir']), readlink($currentLink));

        // Active workers remaining MUST block switch!
        $activeWorkerReport = (new ReconcileRelease())->handle(
            $barrierIntent,
            static fn () => self::fail('Schema must not apply with active workers'),
            static fn () => ['cachesCleared' => true, 'processes' => []],
            static fn () => ['ok' => true],
            countActiveTx: static fn (): int => 0,
            countActiveWorkers: static fn (): int => 2,
        );
        self::assertSame('blocked_active_writers', $activeWorkerReport->status);
        self::assertSame('active_workers_remaining', $activeWorkerReport->reasonCode);

        // Active barrier rejects HTTP POST writes (503) and direct assertWritable() while allowing read-only GET probes!
        self::assertSame(503, $this->post('https://a.test/api/v1/orders', [])->getStatusCode());
        self::assertSame('active', $this->post('https://a.test/api/v1/orders', [])->headers->get('X-Write-Barrier'));
        try {
            (new WriteBarrier())->assertWritable($barrierIntent->barrierFile);
            self::fail('assertWritable must throw when barrier is active');
        } catch (ReleaseException $e) {
            self::assertSame('write_barrier_active', $e->reasonCode);
        }

        // Corrupt barrier file MUST still fail closed!
        file_put_contents($barrierIntent->barrierFile, '{corrupt-json');
        self::assertTrue((new WriteBarrier())->isWriteBlocked($barrierIntent->barrierFile));
        self::assertSame(503, $this->post('https://a.test/api/v1/orders', [])->getStatusCode());
        @unlink($barrierIntent->barrierFile);
        putenv(WriteBarrier::ENV_BARRIER_FILE);

        // N2: Stale PID during process refresh blocks readiness!
        $procReport = (new RefreshProcesses())->run(
            new PointerState($currentLink, $b2Pair['treeDir'], 'b2-studio-1', true),
            static fn (): array => [
                'cachesCleared' => true,
                'processes' => [
                    ['pid' => 2001, 'role' => 'fpm', 'releaseId' => 'b2-studio-1'],
                    ['pid' => 2002, 'role' => 'worker', 'releaseId' => 'b1-studio-1'],
                ],
            ],
        );
        self::assertFalse($procReport->refreshed);
        self::assertSame('stale_process_version', $procReport->reasonCode);
        self::assertSame([2002], $procReport->stalePids);
        $probeRes = (new ProbeRelease())->verify(
            new PointerState($currentLink, $b2Pair['treeDir'], 'b2-studio-1', true),
            $compat,
            $procReport,
            static fn (): array => ['ok' => true],
        );
        self::assertFalse($probeRes->ready);

        // N3: WAL gap, missing V1 object, tampered release tree byte, non-independent control -> VerifyRestoredSet blocks!
        $v1Dir = $this->workDir.'/neg-v1';
        $objSha = $this->writeV1Object($v1Dir.'/obj-1.bin', 'immutable-object-v1');
        $epoch1 = (string) DB::table('dlv_installations')->where('installation_id', self::INSTALL)->value('restore_epoch');
        $baseDigest = self::BASE_RESTRICTION_DIGEST;

        $baseIntent = new RecoveryIntent(
            operationId: 'op-neg',
            installationId: self::INSTALL,
            accountId: self::ACCOUNT,
            product: $this->profile === 'store' ? 'flexstore' : 'flexcms',
            profile: $this->profile,
            backupId: 'B0',
            releaseId: 'b2-studio-1',
            manifestPath: $b2Pair['studioManifestPath'],
            baseManifestPath: $b2Pair['baseManifestPath'],
            releaseTreeDir: $b2Pair['treeDir'],
            expectedSchemaPlanDigest: $b2Pair['schemaPlanDigest'],
            expectedEntitlementSequence: 7,
            startLsn: '0/1500100',
            secondOrderCommitLsn: '0/18000A8',
            targetLsn: '0/18000D0',
            archivedThroughLsn: '0/1800100',
            expectedTimeline: 1,
            objectStoreRoot: $v1Dir,
            expectedObjects: ['obj-1.bin' => $objSha],
            trustRoots: $this->keys->trustRoots(),
            platform: $this->currentPlatform(),
            now: $t0,
            reservationFile: $this->workDir.'/neg-res.json',
        );
        $verifier = new VerifyRestoredSet();

        // 3a: WAL gap
        $walGap = $verifier->compare($baseIntent, new RestoreEvidence('0/18000A0', 1, false, 'sys-app', 'sys-ctrl', $b2Pair['schemaPlanDigest'], 7, 56, $baseDigest, $epoch1, '000000010000000000000002'));
        self::assertFalse($walGap->valid);
        self::assertSame('wal_gap', $walGap->reasonCode);

        // 3b: Non-independent control cluster
        $sameCluster = $verifier->compare($baseIntent, new RestoreEvidence('0/18000D0', 1, true, 'sys-same', 'sys-same', $b2Pair['schemaPlanDigest'], 7, 56, $baseDigest, $epoch1));
        self::assertFalse($sameCluster->valid);
        self::assertSame('control_not_independent', $sameCluster->reasonCode);

        // 3c: Missing V1 object
        unlink($v1Dir.'/obj-1.bin');
        $missingObj = $verifier->compare($baseIntent, new RestoreEvidence('0/18000D0', 1, true, 'sys-app', 'sys-ctrl', $b2Pair['schemaPlanDigest'], 7, 56, $baseDigest, $epoch1));
        self::assertFalse($missingObj->valid);
        self::assertSame('missing_object', $missingObj->reasonCode);

        // 3d: Tampered release tree byte (N05)
        $this->writeV1Object($v1Dir.'/obj-1.bin', 'immutable-object-v1');
        file_put_contents($b2Pair['treeDir'].'/composer.lock', file_get_contents($b2Pair['treeDir'].'/composer.lock').'X');
        $tamperedTree = $verifier->compare($baseIntent, new RestoreEvidence('0/18000D0', 1, true, 'sys-app', 'sys-ctrl', $b2Pair['schemaPlanDigest'], 7, 56, $baseDigest, $epoch1));
        self::assertFalse($tamperedTree->valid);
        self::assertSame('release_tree_tampered', $tamperedTree->reasonCode);

        // N4: External C10 restriction journal negative controls (gap, unconfirmed intent, attribute mismatch, stale epoch, missing journal)!
        $jDir = $this->workDir.'/neg-journal';
        $j = new RestrictionJournal($jDir, self::JOURNAL_SECRET);
        $j->seedBase(self::INSTALL, $epoch1, 56, $baseDigest);
        $r57 = $j->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', '2026-12-16T10:09:00Z'));

        // Unconfirmed intent: ReplayRestrictions blocks completion while still closing local use!
        DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update([
            'restriction_position' => 56,
            'restriction_digest' => $baseDigest,
        ]);
        $fakeRestored = new \FlexCMS\Delivery\Recovery\Data\RestoredCheckpoint(
            true, 'verified', self::INSTALL, 'b2-studio-1', 'b2', $b2Pair['schemaPlanDigest'],
            '0/1500100', '0/18000A8', '0/18000D0', '0/1800100', '0/18000D0', 1, 56, $baseDigest, 7, $epoch1, 1, true,
        );
        $unconfirmedReplay = (new ReplayRestrictions())->through(
            DB::connection('pgsql'),
            $fakeRestored,
            $j->checkpoint(self::INSTALL),
            $j,
            ['media-publication' => static fn (): int => 1],
            'op-unconfirmed',
        );
        self::assertFalse($unconfirmedReplay->complete);
        self::assertSame('unconfirmed_restriction_intent', $unconfirmedReplay->reasonCode);
        self::assertSame(['change-57'], $unconfirmedReplay->pendingIntents);

        // Attribute mismatch on confirm (changed objectRef use-8 -> use-9) MUST fail!
        try {
            $j->confirm(new \FlexCMS\Delivery\Recovery\Data\RestrictionReceipt(
                self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-9', 'revoke', 57, '2026-12-16T10:09:01Z', hash('sha256', 'p'),
            ));
            self::fail('Confirm with changed objectRef must fail');
        } catch (RecoveryException $e) {
            self::assertSame('restriction_phase_mismatch', $e->reasonCode);
        }

        // Valid confirm -> pos 58, then delete pos 57 to simulate truncated journal -> restriction_gap!
        $j->confirm(new \FlexCMS\Delivery\Recovery\Data\RestrictionReceipt(
            self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', 57, '2026-12-16T10:09:01Z', hash('sha256', 'p'),
        ));
        $cp58 = $j->checkpoint(self::INSTALL);
        $j->deleteRecordForNegativeTest(self::INSTALL, 57);
        try {
            $j->verifyChain(self::INSTALL, 56, $baseDigest, $cp58);
            self::fail('Missing pos 57 must raise restriction_gap');
        } catch (RecoveryException $e) {
            self::assertSame('restriction_gap', $e->reasonCode);
        }

        // Missing/unreadable journal fails closed (permits === false, never treated as empty list!).
        $missingJournal = new RestrictionJournal($this->workDir.'/does-not-exist', self::JOURNAL_SECRET);
        self::assertFalse($missingJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'));

        // N4b (T18-R1-02): After external intent at pos 57, losing or tampering with journal records MUST fail closed (permits === false)!
        // 1) Deleted pos 57 while checkpoint is at 57 (empty record list with non-base checkpoint):
        $lostIntentDir = $this->workDir.'/neg-journal-lost-57';
        $lostIntentJournal = new RestrictionJournal($lostIntentDir, self::JOURNAL_SECRET);
        $lostIntentJournal->seedBase(self::INSTALL, $epoch1, 56, $baseDigest);
        $lostIntentJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', '2026-12-16T10:09:00Z'));
        self::assertFalse($lostIntentJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'));
        self::assertTrue($lostIntentJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-9'));
        $lostIntentJournal->deleteRecordForNegativeTest(self::INSTALL, 57);
        self::assertFalse($lostIntentJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'), 'Lost record 57 must fail closed');
        self::assertFalse($lostIntentJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-9'), 'Empty record list with checkpoint 57 must fail closed for all reads');

        // 2) Gap in chain (pos 57 deleted while pos 58 matches checkpoint):
        self::assertFalse($j->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'), 'Chain gap at pos 57 must fail closed');
        self::assertFalse($j->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-9'), 'Chain gap at pos 57 must fail closed for all reads');

        // 3) Tampered MAC/payload on pos 57 while pos 58 matches checkpoint:
        $tamperDir = $this->workDir.'/neg-journal-tamper-57';
        $tamperJournal = new RestrictionJournal($tamperDir, self::JOURNAL_SECRET);
        $tamperJournal->seedBase(self::INSTALL, $epoch1, 56, $baseDigest);
        $tamperJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', '2026-12-16T10:09:00Z'));
        $tamperJournal->confirm(new \FlexCMS\Delivery\Recovery\Data\RestrictionReceipt(
            self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', 57, '2026-12-16T10:09:01Z', hash('sha256', 'p'),
        ));
        self::assertTrue($tamperJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-9'));
        $pos57Path = $tamperDir.'/'.self::INSTALL.'/pos-00000057.json';
        $pos57Data = json_decode((string) file_get_contents($pos57Path), true, flags: JSON_THROW_ON_ERROR);
        $pos57Data['mac'] = str_repeat('0', 64);
        file_put_contents($pos57Path, json_encode($pos57Data, JSON_THROW_ON_ERROR));
        self::assertFalse($tamperJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'), 'Tampered MAC at pos 57 must fail closed');
        self::assertFalse($tamperJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-9'), 'Tampered MAC at pos 57 must fail closed for all reads');

        // 4) T18-R2-02: Uncheckpointed record 57 saved on disk while checkpoint remains at base 56 MUST fail closed (permits === false)!
        $uncheckpointedDir = $this->workDir.'/neg-journal-uncheckpointed-57';
        $uncheckpointedJournal = new RestrictionJournal($uncheckpointedDir, self::JOURNAL_SECRET);
        $uncheckpointedJournal->seedBase(self::INSTALL, $epoch1, 56, $baseDigest);
        $cp56Path = $uncheckpointedDir.'/'.self::INSTALL.'/checkpoint.json';
        $cp56Raw = (string) file_get_contents($cp56Path);
        $orig57 = $uncheckpointedJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', '2026-12-16T10:09:00Z'));
        file_put_contents($cp56Path, $cp56Raw);
        $staleCp56 = $uncheckpointedJournal->checkpoint(self::INSTALL);
        self::assertSame(56, $staleCp56->position);
        self::assertFalse($uncheckpointedJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'), 'Uncheckpointed intent at pos 57 must deny target object');
        self::assertFalse($uncheckpointedJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-9'), 'Uncheckpointed record ahead of checkpoint 56 must fail closed for all reads');
        try {
            $uncheckpointedJournal->verifyChain(self::INSTALL, 56, $baseDigest, $staleCp56);
            self::fail('verifyChain must reject record 57 ahead of checkpoint 56');
        } catch (RecoveryException $e) {
            self::assertSame('restriction_uncheckpointed_entry', $e->reasonCode);
        }

        // 5) T18-V2-R1-01 Scenario A (same changeId): resume begin() + confirm() after 57/56 preserves pos 57 intent, writes pos 58 confirm, advances checkpoint to 58, and ReplayRestrictions passes!
        $resumedIntent57 = $uncheckpointedJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', '2026-12-16T10:09:00Z'));
        self::assertSame(57, $resumedIntent57->position);
        self::assertSame('intent', $resumedIntent57->stage);
        self::assertSame($orig57->digest, $resumedIntent57->digest);
        self::assertSame(57, $uncheckpointedJournal->checkpoint(self::INSTALL)->position);

        $confirmed58 = $uncheckpointedJournal->confirm(new \FlexCMS\Delivery\Recovery\Data\RestrictionReceipt(
            self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', 57, '2026-12-16T10:09:01Z', hash('sha256', 'p'),
        ));
        self::assertSame(58, $confirmed58->position);
        self::assertSame('confirmed', $confirmed58->stage);
        self::assertSame(57, $confirmed58->previous);
        self::assertSame($orig57->digest, $confirmed58->previousDigest);
        $resumedCp58 = $uncheckpointedJournal->checkpoint(self::INSTALL);
        self::assertSame(58, $resumedCp58->position);

        $resumedChain = $uncheckpointedJournal->verifyChain(self::INSTALL, 56, $baseDigest, $resumedCp58);
        self::assertCount(2, $resumedChain);
        self::assertSame(57, $resumedChain[0]->position);
        self::assertSame('intent', $resumedChain[0]->stage);
        self::assertSame(58, $resumedChain[1]->position);
        self::assertSame('confirmed', $resumedChain[1]->stage);

        DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update([
            'restriction_position' => 56,
            'restriction_digest' => $baseDigest,
        ]);
        $resumedReplay = (new ReplayRestrictions())->through(
            DB::connection('pgsql'),
            $fakeRestored,
            $resumedCp58,
            $uncheckpointedJournal,
            ['media-publication' => static fn (): int => 1],
            'op-resume-57-56',
        );
        self::assertTrue($resumedReplay->complete, 'ReplayRestrictions must complete without missing_intent_phase after 57/56 resume');
        self::assertSame('replayed', $resumedReplay->reasonCode);
        self::assertSame(58, $resumedReplay->toPosition);
        self::assertFalse($uncheckpointedJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'), 'Revoked use-8 must remain denied after 57/56 resume');

        // 6) T18-V2-R1-01 Scenario B (independent changeId): begin() with a new changeId after 57/56 MUST NOT overwrite pos 57, writes pos 58, and keeps pos 57 denial intact!
        $uncheckpointedIndepDir = $this->workDir.'/neg-journal-uncheckpointed-57-indep';
        $indepJournal = new RestrictionJournal($uncheckpointedIndepDir, self::JOURNAL_SECRET);
        $indepJournal->seedBase(self::INSTALL, $epoch1, 56, $baseDigest);
        $indepCp56Path = $uncheckpointedIndepDir.'/'.self::INSTALL.'/checkpoint.json';
        $indepCp56Raw = (string) file_get_contents($indepCp56Path);
        $indepOrig57 = $indepJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', '2026-12-16T10:09:00Z'));
        file_put_contents($indepCp56Path, $indepCp56Raw);
        self::assertSame(56, $indepJournal->checkpoint(self::INSTALL)->position);
        self::assertFalse($indepJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'));

        $indepNew58 = $indepJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-58', self::SITE_A, 'media-publication', 'use:use-9', 'revoke', '2026-12-16T10:09:05Z'));
        self::assertSame(58, $indepNew58->position, 'New independent changeId must be appended at pos 58 without overwriting pos 57');
        self::assertSame(57, $indepNew58->previous);
        self::assertSame($indepOrig57->digest, $indepNew58->previousDigest);
        $indepCp58 = $indepJournal->checkpoint(self::INSTALL);
        self::assertSame(58, $indepCp58->position);
        $indepChain = $indepJournal->verifyChain(self::INSTALL, 56, $baseDigest, $indepCp58);
        self::assertCount(2, $indepChain);
        self::assertSame('change-57', $indepChain[0]->changeId);
        self::assertSame('use:use-8', $indepChain[0]->objectRef);
        self::assertSame('change-58', $indepChain[1]->changeId);
        self::assertSame('use:use-9', $indepChain[1]->objectRef);
        self::assertFalse($indepJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'), 'Original pos 57 restriction must remain denied after independent begin()');
        self::assertFalse($indepJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-9'), 'New pos 58 restriction must also be denied');

        // 7) T18-V2-R1-01 Corrupt uncheckpointed tail: tampered pos 57 with checkpoint 56 MUST refuse writes and stay fail-closed!
        $corruptTailDir = $this->workDir.'/neg-journal-uncheckpointed-corrupt-57';
        $corruptTailJournal = new RestrictionJournal($corruptTailDir, self::JOURNAL_SECRET);
        $corruptTailJournal->seedBase(self::INSTALL, $epoch1, 56, $baseDigest);
        $corruptCp56Path = $corruptTailDir.'/'.self::INSTALL.'/checkpoint.json';
        $corruptCp56Raw = (string) file_get_contents($corruptCp56Path);
        $corruptTailJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-57', self::SITE_A, 'media-publication', 'use:use-8', 'revoke', '2026-12-16T10:09:00Z'));
        file_put_contents($corruptCp56Path, $corruptCp56Raw);
        $corruptPos57Path = $corruptTailDir.'/'.self::INSTALL.'/pos-00000057.json';
        $corruptPos57Data = json_decode((string) file_get_contents($corruptPos57Path), true, flags: JSON_THROW_ON_ERROR);
        $corruptPos57Data['mac'] = str_repeat('f', 64);
        file_put_contents($corruptPos57Path, json_encode($corruptPos57Data, JSON_THROW_ON_ERROR));
        try {
            $corruptTailJournal->begin(new RestrictionIntent(self::INSTALL, $epoch1, 'change-58', self::SITE_A, 'media-publication', 'use:use-9', 'revoke', '2026-12-16T10:09:05Z'));
            self::fail('begin() must refuse to advance or overwrite a tampered uncheckpointed tail');
        } catch (RecoveryException $e) {
            self::assertSame('restriction_tampered', $e->reasonCode);
        }
        self::assertSame(56, $corruptTailJournal->checkpoint(self::INSTALL)->position);
        self::assertFalse($corruptTailJournal->permits(self::INSTALL, self::SITE_A, 'media-publication', 'use:use-8'));

        // N6 (Store): VerifyOutcomes blocks on receipt_mismatch (signed 404 / tampered hash) and blocked_missing_order (WAL gap)!
        // Run before closing the CoreX route so installDemo runs on an open route.
        if ($this->profile === 'store') {
            $this->installDemo();
            app(PlanInstall::class)->release();
            $this->configureReceiver(enabled: true, paused: true);
            $deployment = (string) config('corex.scope.deployment_id');
            $routeStub = new \FlexCMS\Delivery\Recovery\Data\RouteEvidence(self::ACCOUNT, $deployment, $this->siteA->physical->bindingId, 1, $this->siteA->physical->accountIncarnation, $epoch1, 4, 'open', [$epoch1]);
            $verifierOut = new VerifyOutcomes();

            // Missing local order when receiver holds receipt -> blocked_missing_order!
            $missingOrderOut = $verifierOut->compare($baseIntent, $routeStub, static fn (): array => [
                'localOrderIds' => ['01a2792e-30c0-7000-8000-000000000001'],
                'externalOrderIds' => ['01a2792e-30c0-7000-8000-000000000001', '01a2792f-30c0-7000-8000-000000000001'],
                'externalEffects' => 2,
                'replayedPosts' => 0,
                'reconciliations' => [],
            ]);
            self::assertFalse($missingOrderOut->reconciled);
            self::assertSame('blocked_missing_order', $missingOrderOut->reasonCode);
            self::assertSame(1, $missingOrderOut->missingOrders);

            // Live signed 404 on Receiver -> receipt_mismatch!
            $this->setReceiverFaults(['fixedNow' => $t0->getTimestamp()]);
            $rec404 = app(OutboxDispatcher::class)->reconcile((string) Str::uuid(), (string) Str::uuid(), $t0);
            self::assertSame('receipt_mismatch', $rec404['code']);

            // N6b (T18-R1-03): Empty or incomplete reconciliations (or wrong restoreEpoch) MUST fail VerifyOutcomes AND block RecoveryReadiness!
            $epoch2Stub = hash('sha256', 't18-r2-new-epoch');
            $routeEpoch2 = new \FlexCMS\Delivery\Recovery\Data\RouteEvidence(self::ACCOUNT, $deployment, $this->siteA->physical->bindingId, 1, $this->siteA->physical->accountIncarnation, $epoch2Stub, 4, 'open', [$epoch1, $epoch2Stub]);
            $oid1 = '01a2792e-30c0-7000-8000-000000000001';
            $oid2 = '01a2792f-30c0-7000-8000-000000000001';
            $validReplay = new \FlexCMS\Delivery\Recovery\Data\ReplayReport(
                complete: true,
                reasonCode: 'replayed',
                fromPosition: 56,
                toPosition: 58,
                finalDigest: $baseDigest,
                replayedChangeIds: ['change-57'],
                pendingIntents: [],
                ownerMutations: 1,
            );
            $operatorApproved = new OperatorApproval(approved: true, operatorId: 'ops-engineer-1', operatorWaitSeconds: 5.0, previousOwnerRetired: true);

            // 1) Empty reconciliations with 2 matching orders, 2 effects, 0 replayed POSTs -> BLOCKED!
            $emptyRecOut = $verifierOut->compare($baseIntent, $routeEpoch2, static fn (): array => [
                'localOrderIds' => [$oid1, $oid2],
                'externalOrderIds' => [$oid1, $oid2],
                'externalEffects' => 2,
                'replayedPosts' => 0,
                'reconciliations' => [],
            ]);
            self::assertFalse($emptyRecOut->reconciled);
            self::assertSame('unreconciled_orders', $emptyRecOut->reasonCode);
            $emptyRecDecision = (new RecoveryReadiness())->assess(
                new \FlexCMS\Delivery\Recovery\Data\RecoveryReport(
                    decision: 'HOLD_RECOVERY_MODE',
                    trafficAllowed: false,
                    operationId: $baseIntent->operationId,
                    restored: $fakeRestored,
                    closedRoute: null,
                    reservation: null,
                    marker: null,
                    replay: $validReplay,
                    route: $routeEpoch2,
                    outcomes: $emptyRecOut,
                    controlTransitions: [],
                    rtoSeconds: 1.0,
                    rpoWalBytes: 0,
                    reasonCode: 'outcomes_unreconciled',
                ),
                $operatorApproved,
            );
            self::assertFalse($emptyRecDecision->trafficAllowed);
            self::assertSame('HOLD_RECOVERY_MODE', $emptyRecDecision->decision);
            self::assertContains('outcomes_unreconciled:unreconciled_orders', $emptyRecDecision->blockingReasons);

            // 2) Incomplete reconciliations (only 1 of 2 orders confirmed) -> BLOCKED!
            $partialRecOut = $verifierOut->compare($baseIntent, $routeEpoch2, static fn (): array => [
                'localOrderIds' => [$oid1, $oid2],
                'externalOrderIds' => [$oid1, $oid2],
                'externalEffects' => 2,
                'replayedPosts' => 0,
                'reconciliations' => [
                    ['status' => 'delivered', 'orderId' => $oid1, 'receiptId' => 'rcpt-1', 'epoch' => $epoch2Stub],
                ],
            ]);
            self::assertFalse($partialRecOut->reconciled);
            self::assertSame('unreconciled_orders', $partialRecOut->reasonCode);

            // 3) Stale epoch in reconciliation receipt (epoch1 instead of epoch2Stub) -> BLOCKED!
            $staleEpochRecOut = $verifierOut->compare($baseIntent, $routeEpoch2, static fn (): array => [
                'localOrderIds' => [$oid1, $oid2],
                'externalOrderIds' => [$oid1, $oid2],
                'externalEffects' => 2,
                'replayedPosts' => 0,
                'reconciliations' => [
                    ['status' => 'delivered', 'orderId' => $oid1, 'receiptId' => 'rcpt-1', 'epoch' => $epoch2Stub],
                    ['status' => 'delivered', 'orderId' => $oid2, 'receiptId' => 'rcpt-2', 'epoch' => $epoch1],
                ],
            ]);
            self::assertFalse($staleEpochRecOut->reconciled);
            self::assertSame('reconciliation_epoch_mismatch', $staleEpochRecOut->reasonCode);
        }

        // N5: CoreX Control negative controls: unresolved ticket blocks drain; literal 'e2' or reused e1 rejected by reopen!
        $ctrl = DB::connection('control');
        $deployment = (string) config('corex.scope.deployment_id');
        $ticketId = (string) Str::uuid();
        $ctrl->table('corex_scope_tickets')->insert([
            'ticket_id' => $ticketId,
            'deployment_id' => $deployment,
            'account_id' => self::ACCOUNT,
            'binding_id' => $this->siteA->physical->bindingId,
            'binding_generation' => $this->siteA->physical->bindingGeneration,
            'restore_epoch' => $epoch1,
            'control_revision' => 1,
            'scope' => '{}',
            'operation_id' => 't18-neg-ticket',
            'attempt' => 1,
            'kind' => 'local_write',
            'state' => 'outstanding',
        ]);
        $accountRef = new AccountRef(self::ACCOUNT, 'boxed', 'active', [], []);
        try {
            (new RecoverRoute())->retire(app(DatabaseScopeControl::class), $ctrl, $accountRef, 1);
            self::fail('Outstanding ticket must block route drain');
        } catch (RecoveryException $e) {
            self::assertSame('unresolved_scope_tickets', $e->reasonCode);
        } finally {
            $ctrl->table('corex_scope_tickets')->where('ticket_id', $ticketId)->delete();
        }
        // Now drain succeeds (rev 2 -> 3), then test invalid literal 'e2' and reused e1 in reopen!
        $closed = (new RecoverRoute())->retire(app(DatabaseScopeControl::class), $ctrl, $accountRef, 2);
        self::assertSame(3, $closed->closedRevision);

        try {
            new PhysicalBinding($deployment, $closed->previousBindingId, $closed->previousBindingGeneration, $closed->previousAccountIncarnation, 'e2', 'open', 4);
            self::fail('Literal non-64-hex e2 must be rejected by PhysicalBinding');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            app(DatabaseScopeControl::class)->reopen(
                self::ACCOUNT,
                3,
                new PhysicalBinding($deployment, $closed->previousBindingId, $closed->previousBindingGeneration, $closed->previousAccountIncarnation, $epoch1, 'open', 4),
                static fn (): bool => true,
            );
            self::fail('Reusing old epoch e1 in reopen must be rejected');
        } catch (ScopeContextMismatch) {
            self::assertTrue(true);
        }

        $this->assertCleanScopeTickets();
    }

    /**
     * 5) Physical PG17 PITR Verification: validates real `pg_basebackup` + WAL archive + `recovery_target_lsn`
     *    when provided by the outer PG17 PITR harness (`T18_PITR_REPORT`), or live PG17 WAL/LSN checks standalone.
     */
    public function testPhysicalPitrStandVerification(): void
    {
        $reportPath = (string) getenv('T18_PITR_REPORT');
        if ($reportPath !== '' && is_file($reportPath)) {
            $pitr = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue((bool) ($pitr['basebackupOk'] ?? false), 'Real pg_basebackup B0 must succeed');
            self::assertTrue((bool) ($pitr['walArchived'] ?? false), 'Real WAL archiving through targetLSN must succeed');
            self::assertTrue((bool) ($pitr['pitrRestored'] ?? false), 'Real PG17 PITR recovery_target_lsn must promote');
            self::assertTrue((bool) ($pitr['walGapBlocked'] ?? false), 'Missing WAL segment PITR control must fail to reach targetLSN');
            self::assertSame(2, (int) ($pitr['restoredOrderCount'] ?? 0));
            self::assertFalse((bool) ($pitr['lateRevocationPresentBeforeReplay'] ?? true), '10:09 revocation must NOT be present in 10:07 PITR target');
            self::assertGreaterThanOrEqual(0, VerifyRestoredSet::compareLsn((string) $pitr['actualRestoredLsn'], (string) $pitr['targetLsn']));
            self::assertNotSame($pitr['appClusterId'], $pitr['controlClusterId']);
        } else {
            // Standalone live PG17 WAL & LSN arithmetic verification when outer PITR container wrapper is not attached.
            $lsn1 = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
            DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update([
                'desired_release' => 'b2-studio-1',
                'active_release' => 'b2-studio-1',
            ]);
            $lsn2 = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
            self::assertGreaterThanOrEqual(0, VerifyRestoredSet::compareLsn($lsn2, $lsn1));
            self::assertGreaterThanOrEqual(1, (int) DB::selectOne('SELECT timeline_id FROM pg_control_checkpoint()')->timeline_id);
        }

        $this->assertCleanScopeTickets();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Reproduces J7 generations g43 -> g44 -> g45 -> g46 (with closed draft d8)
     * and compares HTML, HTTP API v1, and NMinusOne across g44/g45/g46.
     *
     * @return array<string, mixed>
     */
    private function runJ7GenerationsAndCompareChannels(bool $includeMediaAndPoints = false): array
    {
        $use8Grant = null;
        $use9Grant = null;
        $preparedGrants = [];
        $sourceFileId = null;
        $pointSnapshot = null;
        if ($includeMediaAndPoints) {
            $pointSnapshot = $this->seedPickupPointsAndPrepareSnapshot(4);
            $g8 = $this->prepareRealGdGrant('upload-j8-img', 'use-8', self::CONSUMER_DELIVERY, 'intro', 'image');
            $g9 = $this->prepareRealGdGrant('upload-j8-img', 'use-9', self::CONSUMER_IMG_PAGE, 'intro', 'image', existingSource: $g8['source']);
            $use8Grant = $g8['grant']->ref;
            $use9Grant = $g9['grant']->ref;
            $preparedGrants = [$g8['grant'], $g9['grant']];
            $sourceFileId = $g8['source']->fileId;
        }

        $buildDeliveryRev = function (?Placement $notice = null) use ($use8Grant, $use9Grant, $sourceFileId, $includeMediaAndPoints): int {
            $introOverrides = ['heading' => 'Выдача', 'text' => 'Как найти пункт'];
            if ($use8Grant !== null && $sourceFileId !== null) {
                $introOverrides['image'] = [
                    'fileRef' => $sourceFileId,
                    'alt' => 'Вывеска пункта',
                    'decorative' => false,
                ];
            }
            $placements = [new Placement('intro', 'core.text-media', 1, 'default', overrides: $introOverrides)];
            if ($includeMediaAndPoints) {
                $placements[] = new Placement('front-7', 'studio.pickup-points', 1, 'default', overrides: ['collection' => 'city', 'limit' => 2]);
            }
            if ($notice !== null) {
                $placements[] = $notice;
            }
            $rev = $this->sealDocumentAs(
                $this->editorA,
                'delivery',
                NodeKind::Page,
                new PageBody(null, 'delivery', ['title' => 'Выдача'], ['main' => new Slot('main', $placements)]),
            )->revision;

            if ($use9Grant !== null && $sourceFileId !== null) {
                $this->sealDocumentAs(
                    $this->editorA,
                    'img-page',
                    NodeKind::Page,
                    new PageBody(
                        null,
                        'img-page',
                        ['title' => 'Фото пункта'],
                        ['main' => new Slot('main', [new Placement('intro', 'core.text-media', 1, 'default', overrides: [
                            'heading' => 'Фото',
                            'text' => 'Второе использование',
                            'image' => ['fileRef' => $sourceFileId, 'alt' => 'Второе фото', 'decorative' => false],
                        ])])],
                    ),
                );
            }

            return $rev;
        };

        $revisions = ['delivery' => ['ru' => $buildDeliveryRev()]];
        if ($use9Grant !== null) {
            $revisions['img-page'] = ['ru' => 1];
        }
        $snapshotsArg = $pointSnapshot !== null ? ['city' => $pointSnapshot->toArray()] : [];

        // Seed base generation g43 and closed draft d8 on page promo.
        $this->asPublisherA(function () use ($revisions, $snapshotsArg, $preparedGrants): void {
            $candidate = app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(null, $revisions, snapshots: $snapshotsArg, grants: $preparedGrants),
            );
            $m = $candidate->manifest;
            DB::transaction(function () use ($m, $candidate): void {
                $rows = app(GenerationRows::class);
                $rows->ensureHead($this->siteA);
                $seed = null;
                for ($g = 1; $g <= 43; ++$g) {
                    $seed = Manifest::create(
                        self::INSTALL,
                        self::SITE_A,
                        'ru',
                        $g,
                        $g === 1 ? null : $g - 1,
                        'b1',
                        'agency',
                        $m->nodes,
                        $m->routes,
                        grants: $m->grants,
                        assets: $m->assets,
                        canonicalDomain: $m->canonicalDomain,
                    );
                    $rows->insertGeneration(
                        $this->siteA,
                        $seed,
                        "seed-{$g}",
                        $candidate->inputHash,
                        self::PUBLISHER,
                        $candidate->impact->impactHash,
                        (string) Str::uuid(),
                        new DateTimeImmutable(),
                    );
                }
                $rows->insertRoutes($this->siteA, 43, $candidate->routeMap);
                self::assertTrue($rows->advance($this->siteA, new ExpectedHead(null), $seed));
            });
        });

        for ($i = 1; $i <= 8; ++$i) {
            $this->sealDocument('promo', NodeKind::Page, new PageBody(
                null,
                'promo',
                ['title' => "Черновик {$i}"],
                ['main' => new Slot('main', [new Placement('draft', 'core.text-media', 1, 'default', overrides: [
                    'heading' => 'Скрыто',
                    'text' => $i === 8 ? self::DRAFT_CANARY : "d{$i}",
                ])])],
            ));
        }
        $d8Hash = (new DocumentRows())->readDraft($this->siteA, new DocumentKey($this->siteA, 'promo', 'ru'))->canonicalHash();

        // Install purchased extension package pickup.terms through real T17 Filament + CLI worker.
        $digest = $this->seedExtensionPurchase();
        $this->sessionAs($this->adminA);
        $this->post(self::PANEL.'/install', $this->extensionConfirmation($this->adminA))->assertStatus(200);
        $worker = $this->extensionWorker();
        self::assertSame(0, $worker->run(), $worker->getOutput().$worker->getErrorOutput());

        $notice = $this->asEditorA(fn () => app(ReadGrant::class)->palette($this->siteA, Viewer::authenticated($this->siteA), 'pickup.terms'));
        self::assertNotNull($notice);
        $revWithNotice = $buildDeliveryRev($notice['placement']);
        $pubRevs = ['delivery' => ['ru' => $revWithNotice]];
        if ($use9Grant !== null) {
            $pubRevs['img-page'] = ['ru' => (int) DB::table('cms_revisions')->where('node_id', 'img-page')->max('revision')];
        }

        // Publish g44 (extension active)
        $this->publishGen(43, $pubRevs, $notice['binding'], $snapshotsArg, $preparedGrants);
        $g44 = $this->captureChannelParity(44, self::CAPTION);

        // Disable extension offline -> g45 (fallback)
        putenv('FLEXCMS_EXTENSION_CATALOG');
        $this->post(self::PANEL.'/disable', $this->extensionConfirmation($this->extAdminA))->assertStatus(200);
        $g45 = $this->captureChannelParity(45, 'Раздел временно недоступен');

        // Re-enable extension offline -> grantVersion=3 -> publish g46
        $this->post(self::PANEL.'/install', $this->extensionConfirmation($this->adminA))->assertStatus(200);
        self::assertSame(0, $this->extensionWorker()->run());
        $restored = $this->asEditorA(fn () => app(ReadGrant::class)->palette($this->siteA, Viewer::authenticated($this->siteA), 'pickup.terms'));
        self::assertSame(3, $restored['binding']['grantVersion']);
        $this->publishGen(45, $pubRevs, $restored['binding'], $snapshotsArg, $preparedGrants);
        $g46 = $this->captureChannelParity(46, self::CAPTION);

        auth()->forgetGuards();

        return [
            'profile' => $this->profile,
            'packageDigest' => $digest,
            'd8Hash' => $d8Hash,
            'use8Grant' => $use8Grant,
            'use9Grant' => $use9Grant,
            'g44' => $g44,
            'g45' => $g45,
            'g46' => $g46,
        ];
    }

    /** @return array<string, mixed> */
    private function captureChannelParity(int $expectedGen, string $expectedHtmlText): array
    {
        auth()->forgetGuards();
        $htmlResp = $this->get('https://a.test/delivery')->assertStatus(200);
        $html = $htmlResp->getContent();
        self::assertStringContainsString($expectedHtmlText, $html);
        self::assertStringNotContainsString(self::DRAFT_CANARY, $html);

        $apiResp = $this->get('https://a.test/api/v1/page?path=/delivery')->assertStatus(200);
        $apiRaw = $apiResp->getContent();
        self::assertStringNotContainsString(self::DRAFT_CANARY, $apiRaw);
        $api = json_decode($apiRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('g'.$expectedGen, $api['generation']);

        $noticeBlock = null;
        foreach ($api['blocks'] as $b) {
            if (($b['instance'] ?? null) === 'notice-1') {
                $noticeBlock = $b;
            }
        }
        self::assertNotNull($noticeBlock, "Expected notice-1 block in API v1 for g{$expectedGen}");

        $reader = new NMinusOne();
        $nMinusOneOpt = $reader->read($api);
        $nMinusOneReq = $reader->read($api, ['notice-1'], ['/delivery']);

        return [
            'generation' => $expectedGen,
            'htmlSha256' => hash('sha256', $html),
            'apiGeneration' => $api['generation'],
            'noticeBlockStatus' => $noticeBlock['status'],
            'noticeFallbackHref' => $noticeBlock['fallback']['href'] ?? null,
            'nMinusOneOptional' => $nMinusOneOpt,
            'nMinusOneRequired' => $nMinusOneReq,
        ];
    }

    /** @param array<string, array<string, int>> $revisions @param array<string, mixed> $binding @param array<string, mixed> $snapshots @param list<\FlexCMS\MediaPublication\PreparedGrant> $grants */
    private function publishGen(int $base, array $revisions, array $binding, array $snapshots = [], array $grants = []): void
    {
        $this->asPublisherA(function () use ($base, $revisions, $binding, $snapshots, $grants): void {
            $viewer = Viewer::authenticated($this->siteA);
            $changes = new ChangeSet($base, $revisions, snapshots: $snapshots, grants: $grants, purpose: 'extension_enable', activeExtensions: [$binding]);
            $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer, $changes);
            $receipt = app(Publish::class)->handle($this->siteA, $viewer, PublishInput::fromCandidate($candidate, "publish-{$base}"));
            self::assertSame($base + 1, $receipt->generation);
        });
    }

    private function seedExtensionPurchase(): string
    {
        $bytes = $this->keys->signEnvelope('block_data', [
            'format' => 'block-data.v1',
            'kid' => $this->keys->keyForRole('block_data')['kid'],
            'publisher' => 'issuer-test',
            'packageId' => 'pickup.terms',
            'version' => '1.0.0',
            'renderer' => 'notice.v1',
            'hostContract' => 'extension.v1',
            'allowedProfiles' => ['cms', 'store'],
            'fields' => [['key' => 'caption', 'type' => 'plainText', 'required' => true, 'maxLength' => 80]],
            'values' => ['caption' => self::CAPTION],
            'fallback' => 'pickup-info-link',
            'permissions' => [],
        ]);
        $digest = hash('sha256', $bytes);
        file_put_contents($this->workDir."/ext-catalog/{$digest}.json", $bytes);
        DB::table('ext_purchases')->updateOrInsert($this->siteA->key()->columns() + ['grant_id' => 'g-term'], [
            'publisher' => 'issuer-test',
            'package_id' => 'pickup.terms',
            'version' => '1.0.0',
            'profile' => $this->profile,
            'digest' => $digest,
        ]);

        return $digest;
    }

    /** @return array{confirmation: string} */
    private function extensionConfirmation(SiteUser $user): array
    {
        $this->sessionAs($user);
        $html = $this->get(self::PANEL)->assertStatus(200)->assertSee('g-term')->getContent();
        self::assertSame(1, preg_match('/name="confirmation" value="([^"]+)"/', $html, $m));

        return ['confirmation' => $m[1]];
    }

    private function extensionWorker(?string $barrierFile = null): Process
    {
        $env = [
            'SITES_INSTALLER_ID' => false,
            'SITES_TOPOLOGY' => $this->topology,
            'FLEXCMS_EXTENSION_STORAGE' => getenv('FLEXCMS_EXTENSION_STORAGE'),
            'FLEXCMS_EXTENSION_CATALOG' => getenv('FLEXCMS_EXTENSION_CATALOG'),
            'FLEXCMS_EXTENSION_TRUST' => getenv('FLEXCMS_EXTENSION_TRUST'),
        ];
        if ($barrierFile !== null) {
            $env[WriteBarrier::ENV_BARRIER_FILE] = $barrierFile;
        }

        return new Process([PHP_BINARY, 'artisan', 'flex:extensions:run', '--once'], getcwd(), $env);
    }

    /**
     * Builds a cryptographically signed publisher base release + studio release pair and extracts the verified tree.
     *
     * @param  array{0: int, 1: int}  $readRange
     * @param  array{0: int, 1: int}  $writeRange
     * @return array{
     *     baseReleaseId: string,
     *     studioReleaseId: string,
     *     baseManifestPath: string,
     *     studioManifestPath: string,
     *     studioManifestDigest: string,
     *     schemaPlanDigest: string,
     *     treeDir: string
     * }
     */
    private function buildStudioReleasePair(
        string $root,
        string $baseId,
        string $studioId,
        int $baseSeq,
        int $studioSeq,
        array $readRange,
        array $writeRange,
    ): array {
        $product = $this->profile === 'store' ? 'flexstore' : 'flexcms';
        $pkgDir = $root.'/packages';
        $manifestDir = $root.'/manifests';
        $treeDir = $root.'/releases/'.$studioId;
        foreach ([$pkgDir, $manifestDir, $treeDir] as $d) {
            if (! is_dir($d)) {
                mkdir($d, 0700, true);
            }
        }

        $base = TestReleasePackager::buildSignedRelease($this->keys, $pkgDir, $baseId, $product, $this->profile, $baseSeq);
        $baseManifest = $this->resignWithRanges($base['manifestEnvelope'], 'release', $readRange, $writeRange);
        $baseManifestDigest = CanonicalJson::sha256($baseManifest);

        $studio = TestReleasePackager::buildSignedRelease(
            keyring: $this->keys,
            workDir: $pkgDir,
            releaseId: $studioId,
            product: $product,
            profile: $this->profile,
            sequence: $studioSeq,
            isStudio: true,
            baseReleaseId: $baseId,
            baseManifestDigest: $baseManifestDigest,
            baseRelease: $base,
        );
        $studioManifest = $this->resignWithRanges($studio['manifestEnvelope'], 'studio_release', $readRange, $writeRange, $baseManifestDigest);

        $baseManifestPath = $manifestDir.'/'.$baseId.'.json';
        $studioManifestPath = $manifestDir.'/'.$studioId.'.json';
        file_put_contents($baseManifestPath, $baseManifest);
        file_put_contents($studioManifestPath, $studioManifest);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($studio['archivePath']));
        $zip->extractTo($treeDir);
        $zip->close();

        $schemaPlan = json_decode((string) file_get_contents($treeDir.'/bootstrap/schema-plan.json'), true, 512, JSON_THROW_ON_ERROR);
        $schemaPlanDigest = CanonicalJson::sha256((string) file_get_contents($treeDir.'/bootstrap/schema-plan.json'));

        return [
            'baseReleaseId' => $baseId,
            'studioReleaseId' => $studioId,
            'baseManifestPath' => $baseManifestPath,
            'studioManifestPath' => $studioManifestPath,
            'studioManifestDigest' => CanonicalJson::sha256($studioManifest),
            'schemaPlanDigest' => $schemaPlanDigest,
            'treeDir' => $treeDir,
        ];
    }

    /**
     * @param  array{0: int, 1: int}  $readRange
     * @param  array{0: int, 1: int}  $writeRange
     */
    private function resignWithRanges(string $envelopeBytes, string $role, array $readRange, array $writeRange, ?string $baseDigest = null): string
    {
        $env = json_decode($envelopeBytes, true, 512, JSON_THROW_ON_ERROR);
        $payload = json_decode((string) base64_decode((string) $env['payloadB64'], true), true, 512, JSON_THROW_ON_ERROR);
        $payload['readRange'] = $readRange;
        $payload['writeRange'] = $writeRange;
        if ($baseDigest !== null) {
            $payload['baseManifestDigest'] = $baseDigest;
        }

        return $this->keys->signEnvelope($role, $payload);
    }

    /** @param array<string, string> $prev @param array<string, string> $target */
    private function makeReleaseIntent(
        string $opId,
        array $prev,
        array $target,
        int $targetSchemaVersion,
        string $currentLink,
        string $relRoot,
        DateTimeImmutable $now,
    ): ReleaseIntent {
        return new ReleaseIntent(
            installationId: self::INSTALL,
            operationId: $opId,
            product: $this->profile === 'store' ? 'flexstore' : 'flexcms',
            profile: $this->profile,
            previousReleaseId: $prev['studioReleaseId'],
            previousManifestPath: $prev['studioManifestPath'],
            previousBaseManifestPath: $prev['baseManifestPath'],
            previousTreeDir: $prev['treeDir'],
            targetReleaseId: $target['studioReleaseId'],
            targetManifestPath: $target['studioManifestPath'],
            targetBaseManifestPath: $target['baseManifestPath'],
            targetTreeDir: $target['treeDir'],
            schemaPlanDigest: $target['schemaPlanDigest'],
            targetSchemaVersion: $targetSchemaVersion,
            currentLink: $currentLink,
            lockDir: $relRoot.'/lock-host',
            journalDir: $relRoot.'/journal',
            barrierFile: $relRoot.'/shared/write-barrier.json',
            fallbackDir: $relRoot.'/shared/fallback',
            trustRoots: $this->keys->trustRoots(),
            platform: $this->currentPlatform(),
            now: $now,
        );
    }

    /** @return array{php: string, laravel: int, postgresql: int, os: string, architecture: string} */
    private function currentPlatform(): array
    {
        return [
            'php' => '8.5',
            'laravel' => 13,
            'postgresql' => 17,
            'os' => 'linux',
            'architecture' => php_uname('m') === 'x86_64' ? 'x86_64' : php_uname('m'),
        ];
    }

    private function writeV1Object(string $path, string $bytes): string
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($path, $bytes);

        return hash('sha256', $bytes);
    }

    private function copyIntoV1(string $src, string $dst): string
    {
        $dir = dirname($dst);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        copy($src, $dst);

        return (string) hash_file('sha256', $dst);
    }

    private function startReceiverServer(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($sock, "Unable to reserve ephemeral port: {$errstr}");
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        $this->receiverUrl = 'http://127.0.0.1:'.$port;

        $this->receiverProc = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, $this->repoRoot.'/tests/Support/ReceiptReceiver/server.php'],
            $this->repoRoot,
            [
                'T16_RECEIVER_PG_HOST' => $this->receiverPgHost,
                'T16_RECEIVER_PG_PORT' => (string) $this->receiverPgPort,
                'T16_RECEIVER_PG_DB' => $this->receiverPgDb,
                'T16_RECEIVER_PG_USER' => (string) (getenv('T16_RECEIVER_PG_USER') ?: 'postgres'),
                'T16_RECEIVER_PG_PASS' => (string) (getenv('T16_RECEIVER_PG_PASS') ?: 'postgres'),
                'T16_RECEIVER_KEY_ID' => self::KEY_ID,
                'T16_RECEIVER_SOURCE' => self::SOURCE,
                'T16_RECEIVER_SCOPE_REF' => self::SCOPE_REF,
                'T16_RECEIVER_SEND_SECRET' => self::SEND_SECRET,
                'T16_RECEIVER_REPLY_SECRET' => self::REPLY_SECRET,
                'T16_RECEIVER_FAULT_FILE' => $this->faultFile,
            ],
        );
        $this->receiverProc->start();

        $deadline = microtime(true) + 5.0;
        $healthy = false;
        while (microtime(true) < $deadline) {
            $ctx = stream_context_create(['http' => ['timeout' => 0.3, 'ignore_errors' => true]]);
            $resp = @file_get_contents($this->receiverUrl.'/health', false, $ctx);
            if (is_string($resp) && str_contains($resp, '"ok":true')) {
                $healthy = true;
                break;
            }
            usleep(50_000);
        }
        self::assertTrue($healthy, 'ReceiptReceiver did not become healthy');
    }

    /** @param array<string, mixed> $faults */
    private function setReceiverFaults(array $faults): void
    {
        file_put_contents($this->faultFile, json_encode($faults, JSON_THROW_ON_ERROR));
    }

    private function configureReceiver(bool $enabled = true, bool $paused = false, bool $testMode = true): void
    {
        config([
            'storefront.receiver.enabled' => $enabled,
            'storefront.receiver.paused' => $paused,
            'storefront.receiver.testMode' => $testMode,
            'storefront.receiver.receiverId' => self::RECEIVER_ID,
            'storefront.receiver.source' => self::SOURCE,
            'storefront.receiver.scopeRef' => self::SCOPE_REF,
            'storefront.receiver.baseUrl' => $this->receiverUrl,
            'storefront.receiver.keyId' => self::KEY_ID,
            'storefront.receiver.sendSecret' => self::SEND_SECRET,
            'storefront.receiver.replySecret' => self::REPLY_SECRET,
            'storefront.receiver.timeoutSeconds' => 5,
            'storefront.receiver.clockSkewSeconds' => 300,
        ]);
    }

    /** @return array{guest: string, token: string, cartId: string, offer: array<string, mixed>, confirmBody: array<string, mixed>} */
    private function prepareQuotedOrder(): array
    {
        $offers = $this->get('https://a.test/api/v1/offers?ids=v1')->assertStatus(200);
        $token = (string) $offers->headers->get('X-CSRF-Token');
        $guest = (string) session('storefront.guest');
        self::assertNotEmpty($guest);

        $post = fn (string $path, array $body) => $this->withCredentials()->json(
            'POST',
            'https://a.test/api/v1/'.$path,
            $body,
            ['X-CSRF-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()],
            JSON_FORCE_OBJECT,
        );

        $cartId = (string) $post('carts', [])->assertStatus(201)->json('id');
        $post("carts/{$cartId}/quantity", ['expectedVersion' => 1, 'variantId' => 'v1', 'quantity' => 1])->assertStatus(200);
        $post("carts/{$cartId}/pickup", ['expectedVersion' => 2, 'pickupRef' => ['provider' => 'local', 'code' => 'p1']])->assertStatus(200);
        $offer = $post("carts/{$cartId}/quotes", ['expectedVersion' => 3])->assertStatus(201)->json();

        $confirmBody = [
            'cartId' => $offer['cartId'],
            'cartVersion' => $offer['cartVersion'],
            'offerId' => $offer['offerId'],
            'termsHash' => $offer['termsHash'],
            'expectedTotal' => $offer['total'],
        ];

        return compact('guest', 'token', 'cartId', 'offer', 'confirmBody');
    }

    /** @param array<string, mixed> $body */
    private function apiPostOrder(string $guestToken, string $csrfToken, array $body, string $key): \Illuminate\Testing\TestResponse
    {
        return $this->withSession(['storefront.guest' => $guestToken, '_token' => $csrfToken])
            ->withCredentials()
            ->json('POST', 'https://a.test/api/v1/orders', $body, [
                'X-CSRF-Token' => $csrfToken,
                'Idempotency-Key' => $key,
            ], JSON_FORCE_OBJECT);
    }

    private function writeEvidence(string $name, string $content): void
    {
        $dir = getenv('T18_EVIDENCE_DIR');
        if (! is_string($dir) || $dir === '') {
            return;
        }
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents(rtrim($dir, '/').'/'.$name, $content);
    }
}
