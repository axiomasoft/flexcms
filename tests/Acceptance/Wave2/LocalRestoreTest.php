<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Sales\Orders\Data\OrderId;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Laravel\DatabaseScopeControl;
use DateTimeImmutable;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Delivery\Installation\PlanInstall;
use FlexCMS\Delivery\Recovery\Data\OperatorApproval;
use FlexCMS\Delivery\Recovery\Data\RecoveryIntent;
use FlexCMS\Delivery\Recovery\Data\RecoveryReport;
use FlexCMS\Delivery\Recovery\Data\RestoreEvidence;
use FlexCMS\Delivery\Recovery\ReconcileRecovery;
use FlexCMS\Delivery\Recovery\RecoverRoute;
use FlexCMS\Delivery\Recovery\RecoveryException;
use FlexCMS\Delivery\Recovery\RecoveryReadiness;
use FlexCMS\Delivery\Recovery\ReplayRestrictions;
use FlexCMS\Delivery\Recovery\RestrictionJournal;
use FlexCMS\Delivery\Recovery\VerifyRestoredSet;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Queue\PrepareSiteWork;
use FlexCMS\Sites\Queue\SiteJobPayload;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Events\DeliveryException;
use FlexStore\Storefront\Events\OrderPlacedConsumer;
use FlexStore\Storefront\Events\OutboxDispatcher;
use FlexStore\Storefront\Events\SignedExchange;
use FlexStore\Storefront\Queries\ReadOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\Support\ReceiptReceiver\ReceiverRouter;
use Tests\Support\ReceiptReceiver\Signer;
use Tests\Support\RetryTestCase;
use Tests\Support\RetryTimeline;

require_once dirname(__DIR__, 2).'/Support/RetryTestCase.php';
require_once dirname(__DIR__, 3).'/app/Bridge/Boot/CurrentHost.php';
if (! class_exists(WriteBarrier::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
require_once __DIR__.'/RestoreReleases.php';

class_alias(getenv('PROFILE') === 'store' ? RetryTestCase::class : PublicationTestCase::class,
    __NAMESPACE__.'\\RestoreFixture');

final class LocalRestoreTest extends RestoreFixture
{
    use RestoreReleases;

    private RestrictionJournal $restrictions;

    private array $orders = [];

    private array $receipts = [];

    private array $lateReply;

    private array $times = [];

    private int $incident;

    protected function configureRestrictionJournal(): void
    {
        $directory = $this->workDir.'/c10';
        $secret = bin2hex(random_bytes(32));
        $this->restrictions = new RestrictionJournal($directory, $secret);
        $base = $this->restrictions->seedBase(self::INSTALL, $this->siteA->physical->restoreEpoch,
            1, hash('sha256', 't45-initial-checkpoint'));
        DB::table('dlv_installations')->where('installation_id', self::INSTALL)->update([
            'restriction_position' => $base->position, 'restriction_digest' => $base->digest,
        ]);
        config(['media_restrictions' => compact('directory', 'secret') + ['installation_id' => self::INSTALL]]);
    }

    private function mark(string $stage): void
    {
        $this->times[$stage] = (int) ceil((hrtime(true) - $this->incident) / 1e6);
    }

    private function requestStand(string $stage, array $input = []): array
    {
        $path = '/backup/'.$stage;
        file_put_contents("$path.tmp", json_encode($input, JSON_THROW_ON_ERROR));
        rename("$path.tmp", "$path.request");
        $deadline = hrtime(true) + 1800_000_000_000;
        while (! is_file("$path.json")) {
            if (hrtime(true) >= $deadline) {
                self::fail('PG17 stand timeout '.$stage);
            }
            usleep(50_000);
        }

        return json_decode(file_get_contents("$path.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    private function publishSite(): array
    {
        $first = $this->prepareRealGdGrant('upload-t45', 'use-8', self::CONSUMER_DELIVERY, 'intro');
        $second = $this->prepareRealGdGrant('upload-t45', 'use-9', self::CONSUMER_IMG_PAGE, 'intro',
            existingSource: $first['source']);
        $revisions = [];
        foreach (['delivery', 'img-page'] as $node) {
            $blocks = [new Placement('intro', 'core.text-media', 1, 'default', overrides: [
                'heading' => 'T45 photo', 'text' => 'Synthetic delivery',
                'image' => ['fileRef' => $first['source']->fileId, 'alt' => 'Sign', 'decorative' => false],
            ])];
            if ($node === 'img-page') {
                $blocks[] = new Placement('contact-form', 'forms.contact', 1, 'default', overrides: ['heading' => 'Contact']);
            }
            $rev = $this->sealDocument($node, NodeKind::Page, new PageBody(null, $node, ['title' => $node],
                ['main' => new Slot('main', $blocks)]));
            $revisions[$node] = ['ru' => $rev->revision];
        }
        $this->asPublisherA(function () use ($revisions, $first, $second) {
            $viewer = Viewer::authenticated($this->siteA);
            $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer,
                new ChangeSet(null, $revisions, grants: [$first['grant'], $second['grant']]), 't45');
            app(Publish::class)->handle($this->siteA, $viewer, PublishInput::fromCandidate($candidate, 't45-publish'));
        });
        auth()->forgetGuards();
        $this->flushSession();
        $page = $this->get('https://a.test/img-page')->assertStatus(200)->assertSee('T45 photo')->getContent();
        self::assertSame(1, preg_match('~action="(/forms/contact/[^" ]+)"~', $page, $url));
        self::assertSame(1, preg_match('~name="_token" value="([^" ]+)"~', $page, $token));
        $this->withCookie(config('session.cookie'), session()->getId());
        $body = http_build_query(['_token' => $token[1], 'text' => 'synthetic-t45', 'reply' => 'visitor@example.test']);
        $this->call('POST', 'https://a.test'.html_entity_decode($url[1]), [], $this->prepareCookiesForRequest(), [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => strlen($body)], $body)->assertStatus(200);
        self::assertSame(1, DB::table('frm_submissions')->count());
        $this->defaultCookies = [];
        foreach ([$first, $second] as $item) {
            $grant = $item['grant'];
            $bytes = $this->get("https://a.test/media/{$grant->ref->id}/v1")->assertStatus(200)->getContent();
            self::assertSame($grant->sha256, hash('sha256', $bytes));
        }

        return [$first['grant'], $second['grant'], hash('sha256', $first['jpeg'])];
    }

    private function businessRows(): array
    {
        return [
            'documents' => DB::table('cms_revisions')->orderBy('node_id')->pluck('document_hash', 'node_id')->all(),
            'forms' => DB::table('frm_submissions')->get(['receipt', 'body', 'reply'])
                ->mapWithKeys(fn ($row) => [$row->receipt => hash('sha256', $row->body."\0".$row->reply)])->all(),
            'orders' => $this->profile === 'store' ? DB::table('cmz_orders')->orderBy('id')->pluck('id')->all() : [],
        ];
    }

    private function order(bool $capture): void
    {
        auth()->forgetGuards();
        $this->flushSession();
        $flow = $this->prepareQuotedOrder();
        $id = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())
            ->assertStatus(201)->assertJsonPath('testMode', true)->json('orderId');
        $event = DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$id)->sole()->event_id;
        $this->orders[$id] = $flow['confirmBody']['expectedTotal'];
        $now = RetryTimeline::forEvent($event);
        self::assertSame(0, DB::transactionLevel());
        if (! $capture) {
            $this->setReceiverFaults(['fixedNow' => $now->getTimestamp()]);
            self::assertSame(1, app(OutboxDispatcher::class)->relay(1, $now)['delivered']);
        } else {
            // N15. Commit at the independent receiver and hold its signed response across PITR.
            $attempt = app(OrderPlacedConsumer::class)->buildAttempt($event, $id, 1, $this->siteA->physical->restoreEpoch, $now);
            $router = new ReceiverRouter($this->receiverInbox, new Signer([self::KEY_ID => [
                'source' => self::SOURCE, 'sendSecret' => self::SEND_SECRET, 'replySecret' => self::REPLY_SECRET, 'testMode' => true,
            ]]), self::SOURCE, self::SCOPE_REF);
            $ts = $now->getTimestamp();
            $signature = SignedExchange::sign(SignedExchange::signingString(self::KEY_ID, 'POST',
                $attempt->canonicalPath, '-', $ts, $attempt->deliveryId, $attempt->attemptId, $attempt->eventSha256), self::SEND_SECRET);
            $reply = $router->dispatch('POST', $attempt->canonicalPath, [
                'X-Key-Id' => self::KEY_ID, 'X-Timestamp' => (string) $ts, 'X-Delivery-Id' => $attempt->deliveryId,
                'X-Attempt-Id' => $attempt->attemptId, 'X-Signature' => $signature,
            ], $attempt->rawBody, $ts);
            self::assertSame(201, $reply['status']);
            $this->lateReply = [$attempt, $reply, $now->modify('+40 seconds')];
            self::assertNull(DB::table('cmz_outbox_messages')->where('event_id', $event)->sole()->delivered_at);
        }
        $receipt = $this->receiverInbox->find(self::SOURCE, $event);
        self::assertSame($id, $receipt->orderId);
        $this->receipts[$event] = $receipt;
    }

    private function verifyReceipts(): array
    {
        [$attempt, $reply, $now] = $this->lateReply;
        $dispatcher = app(OutboxDispatcher::class);
        self::assertTrue(config('storefront.receiver.paused'));
        self::assertSame(0, DB::transactionLevel());
        try {
            $dispatcher->applyCapturedResponse($attempt, 'POST', $reply['status'], $reply['headers'], $reply['rawBody'], $now);
            self::fail('accepted previous epoch');
        } catch (DeliveryException $e) {
            self::assertSame('stale_epoch_response', $e->reasonCode);
        }
        $this->setReceiverFaults(['fixedNow' => $now->getTimestamp()]);
        $results = $ids = [];
        foreach ($this->receipts as $event => $expected) {
            $live = $this->receiverInbox->find(self::SOURCE, $event);
            self::assertSame($expected->receiptId, $live->receiptId);
            $ids[] = $live->orderId;
            $result = $dispatcher->reconcile($event, $live->orderId, $now);
            self::assertSame($expected->receiptId, $result['receiptId']);
            self::assertSame((int) ($attempt->eventId === $event), $result['casUpdated']);
            $results[] = $result;
        }
        $counts = $this->receiverInbox->counts();
        self::assertSame(2, $counts['getRequests']);

        return ['localOrderIds' => $this->businessRows()['orders'], 'externalOrderIds' => $ids,
            'externalEffects' => $counts['effects'], 'replayedPosts' => $counts['postRequests'] - count($this->receipts),
            'reconciliations' => $results];
    }

    private function runPreviousWorker(SiteJobPayload $work): void
    {
        $worker = $this->cli('b0', $this->release->previousTreeDir, ['-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $job = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $payload = new FlexCMS\Sites\Queue\SiteJobPayload(new FlexCMS\Sites\SiteKey(...$job['site']),
                $job['reference'], $job['scope'], $job['seal']);
            try {
                $payload->handle($app->make(FlexCMS\Sites\Queue\RunSiteWork::class));
                exit(1);
            } catch (CoreX\Context\Exceptions\ScopeStale) {
                echo 'stale';
            }
            PHP]);
        $worker->setInput(json_encode($work, JSON_THROW_ON_ERROR));
        self::assertSame('stale', $worker->mustRun()->getOutput());
        self::assertSame(1, DB::table('sit_nodes')->where('id', self::CONSUMER_DELIVERY)->sole()->version);
    }

    private function editorLogin(): string
    {
        $this->post('https://a.test/admin/login', ['login_key' => 'editor', 'password' => 'cred-e'])
            ->assertStatus(302)->assertRedirect('/admin');
        $id = session()->getId();
        $this->withCookie(config('session.cookie'), $id);
        $this->get('https://a.test/admin')->assertStatus(200);

        return $id;
    }

    public function test_physical_restore_and_compatible_rollback(): void
    {
        self::assertSame('testing', getenv('APP_ENV'));
        $store = $this->profile === 'store';
        $control = DB::connection('control');
        $system = 'select system_identifier::text id from pg_control_system()';
        $appClusterId = DB::selectOne($system)->id;
        $controlClusterId = $control->selectOne($system)->id;
        self::assertSame(getenv('T11_APP_CLUSTER'), $appClusterId);
        self::assertSame(getenv('T11_CONTROL_CLUSTER'), $controlClusterId);
        self::assertNotSame($appClusterId, $controlClusterId);
        $epoch = $this->siteA->physical->restoreEpoch;
        if ($store) {
            self::assertSame(getenv('T45_RECEIVER_CLUSTER'), $this->receiverInbox->clusterSystemIdentifier());
            $demo = $this->installDemo();
            app(PlanInstall::class)->release();
        }
        [$revoke, $keep, $original] = $this->publishSite();
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope(
            $this->editorRoleId, SitesModule::NODE, 'edit', Scope::Account));
        $work = $this->asEditorA(fn () => app(PrepareSiteWork::class)->handle(
            $this->siteA, Viewer::authenticated($this->siteA), self::CONSUMER_DELIVERY, 1, 'Obsolete work'));
        if ($store) {
            $this->order(false);
        }
        $writePauseSeconds = $this->rollback();
        $this->assertCleanScopeTickets();
        self::assertCount($store ? 1 : 0, $this->businessRows()['orders']);

        // V1 includes both the original and the actual GD conversion used by the public route.
        $disk = Storage::disk(config('vaulter-media.disk', 'local'));
        $root = rtrim($disk->path(''), '/');
        self::assertStringStartsWith('/app/storage/', $root);
        $objects = [];
        foreach ($disk->allFiles() as $file) {
            $objects[$file] = hash_file('sha256', "$root/$file");
        }
        self::assertContains($keep->sha256, $objects);
        self::assertContains($original, $objects);
        $archive = $this->workDir.'/objects.tar';
        (new Process(['tar', '-cf', $archive, '-C', $root, '.']))->mustRun();
        $base = $this->requestStand('base');
        self::assertTrue($base['basebackupOk']);
        $startLsn = $base['startLsn'];
        if ($store) {
            $this->asAdminA(fn ($scope) => app(Transactions::class)->run(fn () => app(WorkScopeRunner::class)->run($scope, fn () => Inventory::stock()->receive(new ReceiveStock(
                new StockItemId($demo->item), new LocationId($demo->location), 1, 't45-restock')))));
            $this->order(true);
            self::assertSame([2, 2, 2, 0], array_values($this->receiverInbox->counts()));
            $this->configureReceiver(enabled: true, paused: true);
        }
        $oldSession = $this->editorLogin();
        $before = $this->businessRows();
        self::assertCount(2, $before['documents']);
        self::assertCount($store ? 2 : 0, $before['orders']);
        $this->assertCleanScopeTickets();
        $committed = DB::selectOne('select pg_current_wal_flush_lsn()::text lsn')->lsn;
        self::assertGreaterThan(0, VerifyRestoredSet::compareLsn($committed, $base['baseEndLsn']));
        // Fence the target with two WAL records before the late transaction.
        $target = DB::selectOne("select pg_create_restore_point('T45')::text lsn, clock_timestamp() at_target");
        $targetLsn = $target->lsn;
        $limit = DB::selectOne("select pg_create_restore_point('T45-limit')::text lsn")->lsn;
        $segment = DB::selectOne('select pg_walfile_name(?::pg_lsn) name', [$targetLsn])->name;
        $timeline = DB::selectOne('select timeline_id from pg_control_checkpoint()')->timeline_id;
        $this->asPublisherA(fn () => app(RevokeGrant::class)->handle(
            $this->siteA, Viewer::authenticated($this->siteA), $revoke->ref, 't45-revoke'));
        $cp = $this->restrictions->checkpoint(self::INSTALL);
        self::assertSame(3, $cp->position);
        self::assertNotNull(DB::table('mga_grants')->where('use_id', 'use-8')->sole()->revoked_at);
        $end = DB::selectOne('select pg_current_wal_flush_lsn()::text lsn, clock_timestamp() at_end');
        $through = $end->lsn;
        $lastSegment = DB::selectOne('select pg_walfile_name(?::pg_lsn) name', [$through])->name;
        DB::selectOne('select pg_switch_wal()');
        $wal = $this->requestStand('archive', compact('segment', 'lastSegment'));
        self::assertTrue($wal['walArchived']);

        $this->incident = hrtime(true);
        $account = new AccountRef(self::ACCOUNT, 'boxed', 'active', [], []);
        $routes = app(DatabaseScopeControl::class);
        $closed = (new RecoverRoute)->retire($routes, $control, $account, 1);
        self::assertSame(3, $closed->closedRevision);
        $this->mark('drain');
        self::assertSame(0, DB::transactionLevel());
        DB::disconnect('pgsql');
        self::assertTrue(rename($root, $root.'-offline'));
        $restored = $this->requestStand('restore', compact('targetLsn'));
        self::assertTrue($restored['walGapBlocked']);
        self::assertTrue($restored['pitrRestored']);
        $this->mark('postgres');
        DB::reconnect('pgsql');
        $live = DB::selectOne("select pg_last_wal_replay_lsn()::text replay, pg_is_in_recovery() recovering,
            current_setting('data_directory') dir, timeline_id from pg_control_checkpoint()");
        self::assertFalse($live->recovering);
        self::assertSame('/restore/data', $live->dir);
        self::assertSame($appClusterId, DB::selectOne($system)->id);
        self::assertSame($controlClusterId, $control->selectOne($system)->id);
        self::assertGreaterThan($timeline, $live->timeline_id);
        $actualRestoredLsn = $live->replay;
        self::assertGreaterThanOrEqual(0, VerifyRestoredSet::compareLsn($actualRestoredLsn, $targetLsn));
        self::assertLessThanOrEqual(0, VerifyRestoredSet::compareLsn($actualRestoredLsn, $limit));
        $tail = DB::selectOne('select pg_wal_lsn_diff(?::pg_lsn, ?::pg_lsn)::bigint bytes,
            extract(epoch from (?::timestamptz - ?::timestamptz))::float8 seconds',
            [$through, $actualRestoredLsn, $end->at_end, $target->at_target]);
        self::assertGreaterThan(0, $tail->bytes);
        self::assertGreaterThan(0, $tail->seconds);
        self::assertSame(VerifyRestoredSet::lsnDiffBytes($through, $actualRestoredLsn), $tail->bytes);
        self::assertSame($before, $this->businessRows());
        $marker = DB::table('dlv_installations')->sole();
        self::assertSame($epoch, $marker->restore_epoch);
        self::assertSame(1, $marker->restriction_position);
        $lateRevocationPresentBeforeReplay = DB::table('mga_grants')->where('use_id', 'use-8')->sole()->revoked_at !== null;
        self::assertFalse($lateRevocationPresentBeforeReplay);
        mkdir($root, 0700);
        (new Process(['tar', '-xf', $archive, '-C', $root]))->mustRun();
        $tree = $this->extract('/pair/'.$this->profile, 'b1', 'recovered');
        self::assertSame('b1', $marker->active_release);
        foreach (['pgsql', 'control'] as $alias) {
            $this->schema('b1', $tree, $alias, 'compare');
        }
        $this->mark('objectsAndCode');
        $intent = new RecoveryIntent('t45-recovery', self::INSTALL, self::ACCOUNT, $this->release->product,
            $this->profile, 'B0', $marker->active_release, $this->release->targetManifestPath, null, $tree,
            $this->release->schemaPlanDigest, 0, $startLsn, $committed, $targetLsn, $through, $timeline,
            $root, $objects, $this->release->trustRoots, $this->release->platform, new DateTimeImmutable,
            $this->workDir.'/reservation.json');
        // No purchased entitlements are installed in this synthetic pair.
        $evidence = new RestoreEvidence($actualRestoredLsn, $live->timeline_id, $wal['walArchived'],
            $appClusterId, $controlClusterId, hash_file('sha256', "$tree/bootstrap/schema-plan.json"), 0,
            $marker->restriction_position, $marker->restriction_digest, $marker->restore_epoch);
        $recover = function (?string $interrupt = null) use ($intent, $evidence, $routes, $control, $account, $store) {
            $this->restrictions->assertAvailable(self::INSTALL);

            return (new ReconcileRecovery)->handle($intent, $evidence, DB::connection('pgsql'), $routes,
                $control, $account, 1, $this->restrictions, $this->restrictions->checkpoint(self::INSTALL),
                ['media-publication' => ReplayRestrictions::mediaPublicationHandler()],
                $store ? fn () => $this->verifyReceipts() : null,
                invalidateRuntimeState: function () {
                    auth()->forgetGuards();
                    $this->flushSession();
                    cache()->flush();
                }, interruptAt: $interrupt);
        };
        $checkpoint = $this->workDir.'/c10/'.self::INSTALL.'/checkpoint.json';
        self::assertTrue(rename($checkpoint, $checkpoint.'.held'));
        try {
            $recover();
            self::fail('missing restriction checkpoint accepted');
        } catch (RecoveryException $e) {
            self::assertSame('checkpoint_missing', $e->reasonCode);
            self::assertSame('closed', $routes->resolve($account)->mode);
            self::assertFileDoesNotExist($intent->reservationFile);
        } finally {
            rename($checkpoint.'.held', $checkpoint);
        }
        try {
            $recover('before_reopen');
            self::fail('reopen not interrupted');
        } catch (RecoveryException $e) {
            self::assertSame('interrupted_before_reopen', $e->reasonCode);
        }
        $this->mark('rotateAndReplay');
        $reserved = DB::table('dlv_installations')->sole();
        self::assertSame('recovering', $reserved->stage);
        self::assertSame('closed', $routes->resolve($account)->mode);
        self::assertNotSame($epoch, $reserved->restore_epoch);
        self::assertSame($cp->digest, $reserved->restriction_digest);
        self::assertNotNull(DB::table('mga_grants')->where('use_id', 'use-8')->sole()->revoked_at);
        $reservation = hash_file('sha256', $intent->reservationFile);
        $report = $recover();
        $this->mark('resumeAndGet');
        self::assertSame('CONTINUE_RECONCILIATION', $report->decision, $report->reasonCode);
        self::assertFalse($report->trafficAllowed);
        self::assertSame($reservation, hash_file('sha256', $intent->reservationFile));
        self::assertSame([$epoch, $reserved->restore_epoch], $report->route->usedEpochs);
        self::assertSame($reserved->restore_epoch, $report->route->restoreEpoch);
        self::assertSame(4, $report->route->controlRevision);
        self::assertSame(0, $report->replay->ownerMutations);
        self::assertSame($cp->position, $report->replay->toPosition);
        self::assertSame($tail->bytes, $report->rpoWalBytes);
        $this->assertCleanScopeTickets();
        $gate = new RecoveryReadiness;
        self::assertFalse($gate->assess($report, new OperatorApproval(false, '', 0, true))->trafficAllowed);
        // The synthetic operator authorizes isolated probes only. No external listener is exposed.
        $report = new RecoveryReport(...array_replace((array) $report,
            ['rtoSeconds' => (hrtime(true) - $this->incident) / 1e9]));
        $decision = $gate->assess($report, new OperatorApproval(true, 'local-test', 0, true,
            ['businessRows' => $this->businessRows() === $before, 'closedSource' => $restored['sourceStopped']]));
        self::assertTrue($decision->trafficAllowed, implode(',', $decision->blockingReasons));
        $this->mark('readiness');
        self::assertSame(1, DB::table('dlv_installations')->where('stage', 'recovering')
            ->where('restore_epoch', $decision->restoreEpoch)->update(['stage' => 'ready']));
        $this->siteA = $this->resolveSite('a');
        self::assertSame($reserved->restore_epoch, $this->siteA->physical->restoreEpoch);
        $users = app(SiteUserProvider::class);
        self::assertNull($users->retrieveById($this->adminA->getAuthIdentifier()));
        $this->adminA = $users->member($this->siteA, self::ADMIN, 1);
        self::assertNotNull($users->retrieveById($this->adminA->getAuthIdentifier()));
        $this->runPreviousWorker($work);
        $this->withCookie(config('session.cookie'), $oldSession);
        $this->get('https://a.test/admin')->assertStatus(403);
        self::assertNotSame($oldSession, $this->editorLogin());
        $this->defaultCookies = [];
        $this->flushSession();
        $this->get('https://a.test/img-page')->assertStatus(200)->assertSee('T45 photo');
        $this->get("https://a.test/media/{$revoke->ref->id}/v1")->assertStatus(410);
        $this->get("https://b.test/media/{$revoke->ref->id}/v1")->assertStatus(404);
        $image = $this->get("https://a.test/media/{$keep->ref->id}/v1")->assertStatus(200)->getContent();
        self::assertSame($keep->sha256, hash('sha256', $image));
        $submission = DB::table('frm_submissions')->sole();
        self::assertSame(['synthetic-t45', 'visitor@example.test'], [$submission->body, $submission->reply]);
        $newPosts = 0;
        if ($store) {
            foreach ($this->orders as $id => $price) {
                $order = $this->asAdminA(fn () => app(ReadOrder::class)->handle(
                    $this->siteA, Viewer::authenticated($this->siteA), new OrderId($id)));
                self::assertSame($price, $order['total']);
            }
            self::assertSame(2, $this->stockLevel($demo)->reserved);
            self::assertSame(0, app(OutboxDispatcher::class)->relay(10, $this->lateReply[2])['claimed']);
            $newPosts = $this->receiverInbox->counts()['postRequests'] - count($this->receipts);
            self::assertSame(0, $newPosts);
            self::assertSame(2, $this->receiverInbox->counts()['effects']);
        }
        self::assertSame($before, $this->businessRows());
        $this->assertCleanScopeTickets();
        $openTickets = $control->table('corex_scope_tickets')->whereIn('state', ['outstanding', 'unknown', 'conflicting'])->count();
        $rtoSeconds = (int) ceil((hrtime(true) - $this->incident) / 1e9);
        self::assertLessThanOrEqual(1800, $rtoSeconds);
        $facts = $base + $wal + $restored + compact('appClusterId', 'controlClusterId', 'targetLsn', 'actualRestoredLsn',
            'lateRevocationPresentBeforeReplay', 'writePauseSeconds', 'rtoSeconds', 'newPosts', 'openTickets') + [
                'scope' => 'local', 'profile' => $this->profile, 'elapsedMs' => $this->times,
                'restoredOrderCount' => count($report->outcomes->localOrderIds), 'lostOrders' => $report->outcomes->missingOrders,
                'documents' => count($before['documents']), 'forms' => count($before['forms']),
                'secondOrderCommitLsn' => $store ? $committed : null, 'timeline' => [$timeline, $live->timeline_id],
                'targetTime' => $target->at_target, 'archivedThroughTime' => $end->at_end, 'archivedThroughLsn' => $through,
                'tailSeconds' => $tail->seconds, 'tailBytes' => $tail->bytes, 'objectBytes' => filesize($archive),
                'restrictionPosition' => $decision->lastVerifiedRestrictionPosition, 'controlRevision' => $report->route->controlRevision,
            ];
        self::assertNotFalse(file_put_contents('/backup/pitr.json', json_encode($facts, JSON_THROW_ON_ERROR)));
    }
}
