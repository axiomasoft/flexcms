<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use DateTimeImmutable;
use FlexCMS\Delivery\Recovery\Data\ClosedRoute;
use FlexCMS\Delivery\Recovery\Data\EpochReservation;
use FlexCMS\Delivery\Recovery\ReadInstallationMarker;
use FlexCMS\Delivery\Recovery\RotateRestoreEpoch;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Sites\Denied;
use FlexStore\Storefront\Events\DeliveryException;
use FlexStore\Storefront\Events\OutboxDispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\RetryTestCase;
use Tests\Support\RetryTimeline;

require_once dirname(__DIR__, 2).'/Support/RetryTestCase.php';

final class OutboxEpochFenceTest extends RetryTestCase
{
    private string $order;

    private string $event;

    private DateTimeImmutable $start;

    private OutboxDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(17, (int) DB::selectOne("select current_setting('server_version_num')::int / 10000 as major")->major);
        $this->installDemo();
        $flow = $this->prepareQuotedOrder();
        $this->order = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())
            ->assertStatus(201)->json('orderId');
        $this->event = DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$this->order)->sole()->event_id;
        $this->start = RetryTimeline::forEvent($this->event);
        $this->dispatcher = app(OutboxDispatcher::class);
    }

    public function test_manual_get_cannot_steal_live_lease(): void
    {
        $this->setReceiverFaults(['fixedNow' => $this->start->getTimestamp()]);
        $worker = $this->dispatcher->relay(1, $this->start, beforeWriteBack: function (): void {
            self::assertSame(0, DB::transactionLevel());
            $manual = $this->dispatcher->reconcile($this->event, $this->order, $this->start);
            self::assertSame('ownership_lost', $manual['code'], 'GET must not consume a live worker lease');
            self::assertSame(0, $manual['casUpdated']);
            self::assertNull($this->row()->delivered_at);
        });
        self::assertSame(1, $worker['delivered']);
        self::assertSame([1, 1, 1, 1], array_values($this->receiverInbox->counts()));
        $this->assertCleanScopeTickets();
    }

    public function test_write_time_follows_network_response(): void
    {
        $after = null;
        $worker = $this->dispatcher->relay(1, beforeWriteBack: function () use (&$after): void {
            $after = new DateTimeImmutable(DB::selectOne('select clock_timestamp() as instant')->instant);
        });
        self::assertSame(1, $worker['delivered']);
        self::assertGreaterThanOrEqual($after, new DateTimeImmutable($this->row()->delivered_at));
        $this->assertCleanScopeTickets();
    }

    public static function outcomes(): array
    {
        return [
            'receipt' => ['delivered', []],
            'retry' => ['deferred', ['postStatus' => 503]],
            'stop' => ['needs_review', ['tamperResponseByte' => true]],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_rotation_fences_every_relay_outcome(string $expected, array $faults): void
    {
        $this->setReceiverFaults($faults + ['fixedNow' => $this->start->getTimestamp()]);
        $worker = $this->dispatcher->relay(1, $this->start, beforeWriteBack: function ($claim, $kind) use ($expected): void {
            self::assertSame($expected, $kind);
            self::assertSame(0, DB::transactionLevel());
            $this->rotate();
        });
        self::assertSame(1, $worker['ownershipLost']);
        self::assertSame('stale_epoch', $worker['outcomes'][0]['code']);
        $this->assertUntouchedLease();
    }

    #[DataProvider('outcomes')]
    public function test_expired_worker_cannot_write_without_successor(string $expected, array $faults): void
    {
        $this->setReceiverFaults($faults + ['fixedNow' => $this->start->getTimestamp()]);
        $worker = $this->dispatcher->relay(1, $this->start, beforeWriteBack: function ($claim, $kind) use ($expected): DateTimeImmutable {
            self::assertSame($expected, $kind);

            return $this->start->modify('+300 seconds');
        });
        self::assertSame(1, $worker['ownershipLost']);
        $this->assertUntouchedLease();
    }

    public function test_epoch_captured_at_claim_before_dispatch(): void
    {
        $worker = $this->dispatcher->relay(1, $this->start, simulateCrashAfterClaim: function (): bool {
            $this->rotate();

            return false;
        });
        self::assertSame(1, $worker['ownershipLost']);
        self::assertSame([0, 0, 0, 0], array_values($this->receiverInbox->counts()));
        $this->assertUntouchedLease();
    }

    public function test_channel_must_belong_to_accepted_cart_site(): void
    {
        $step = DB::table('dlv_steps')->where('step', 'storefront.v1')->where('site_id', self::SITE_A)->sole();
        $other = (array) $step;
        $other['site_id'] = self::SITE_B;
        $other['operation_id'] = (string) Str::uuid();
        DB::table('dlv_steps')->insert($other);
        $refs = CanonicalJson::decodeStrict($step->result_refs);
        $refs['channel'] = (string) Str::uuid();
        DB::table('dlv_steps')->where('step', 'storefront.v1')->where('site_id', self::SITE_A)
            ->update(['result_refs' => CanonicalJson::encode($refs), 'postcondition_digest' => CanonicalJson::digest($refs)]);
        $worker = $this->dispatcher->relay(1, $this->start);
        self::assertSame(0, $worker['delivered']);
        self::assertSame([0, 0, 0, 0], array_values($this->receiverInbox->counts()));
        self::assertNull($this->row()->delivered_at);
        $this->assertCleanScopeTickets();
    }

    public function test_guest_b_cannot_claim_site_a_event(): void
    {
        $before = $this->row();
        self::assertSame(0, (int) $before->attempts);
        self::assertLessThanOrEqual($this->start, new DateTimeImmutable($before->available_at));
        $this->asGuestB(fn () => $this->assertRelayDenied());
        self::assertEquals($before, $this->row());
        self::assertSame([0, 0, 0, 0], array_values($this->receiverInbox->counts()));
        $this->assertCleanScopeTickets();
    }

    public function test_editor_b_cannot_reap_expired_site_a_lease(): void
    {
        DB::table('cmz_outbox_messages')->where('event_id', $this->event)
            ->update(['attempts' => OutboxDispatcher::MAX_ATTEMPTS]);
        $before = $this->row();
        $this->asEditorB(fn () => $this->assertRelayDenied());
        self::assertEquals($before, $this->row());
        self::assertSame([0, 0, 0, 0], array_values($this->receiverInbox->counts()));
        $this->assertCleanScopeTickets();
    }

    private function assertRelayDenied(): void
    {
        try {
            $result = $this->dispatcher->relay(1, $this->start);
            self::fail("Site relay allowed: claimed={$result['claimed']}, reaped=".count($result['reaped']));
        } catch (Denied $error) {
            self::assertSame(403, $error->getCode());
        }
    }

    public function test_another_site_cannot_look_up_the_receipt(): void
    {
        $time = $this->lostReply();
        try {
            $this->asEditorB(fn () => $this->dispatcher->reconcile($this->event, $this->order, $time));
            self::fail('Foreign site reached receipt lookup.');
        } catch (DeliveryException $error) {
            self::assertSame('missing_order', $error->reasonCode);
        }
        self::assertSame(0, $this->receiverInbox->counts()['getRequests']);
        self::assertNull($this->row()->delivered_at);
        $this->assertCleanScopeTickets();
    }

    public function test_relay_cannot_confirm_replaced_event(): void
    {
        $replacement = (string) Str::uuid();
        $worker = $this->dispatcher->relay(1, $this->start, beforeWriteBack: function () use ($replacement): void {
            DB::table('cmz_outbox_messages')->where('event_id', $this->event)->update(['event_id' => $replacement]);
        });
        self::assertSame(1, $worker['ownershipLost']);
        self::assertSame(1, $this->receiverInbox->counts()['effects']);
        self::assertNull(DB::table('cmz_outbox_messages')->where('event_id', $replacement)->sole()->delivered_at);
        $this->assertCleanScopeTickets();
    }

    public function test_signed_receipt_cannot_confirm_different_local_order(): void
    {
        $time = $this->lostReply();
        $other = (string) Str::uuid();
        DB::table('cmz_outbox_messages')->where('event_id', $this->event)
            ->update(['aggregate_ref' => 'order:'.$other, 'payload->order_id' => $other]);
        $manual = $this->dispatcher->reconcile($this->event, $this->order, $time);
        self::assertSame('receipt_mismatch', $manual['code']);
        self::assertSame(0, $manual['casUpdated']);
        self::assertNull($this->row()->delivered_at);
        $this->assertCleanScopeTickets();
    }

    public function test_rollback_and_zero_row_cas_allow_fresh_get(): void
    {
        $time = $this->lostReply();
        $before = $this->row();
        DB::unprepared(<<<'SQL'
            create function t23_reject_confirmation() returns trigger language plpgsql as $$
            begin
                if current_setting('t23.reject', true) = 'skip' then
                    return null;
                end if;
                raise exception 't23_before_cas';
            end; $$;
            create trigger t23_before_cas before update of delivered_at on cmz_outbox_messages
                for each row execute function t23_reject_confirmation();
            SQL);
        try {
            try {
                $this->dispatcher->reconcile($this->event, $this->order, $time);
                self::fail('Expected PostgreSQL rollback');
            } catch (QueryException $e) {
                self::assertStringContainsString('t23_before_cas', $e->getMessage());
                self::assertSame(0, DB::transactionLevel());
                self::assertEquals($before, $this->row());
            }
            DB::statement("set t23.reject = 'skip'");
            $skipped = $this->dispatcher->reconcile($this->event, $this->order, $time);
            self::assertSame('ownership_lost', $skipped['code']);
            self::assertSame(0, $skipped['casUpdated']);
            self::assertEquals($before, $this->row());
        } finally {
            DB::statement('drop trigger t23_before_cas on cmz_outbox_messages');
            DB::statement('drop function t23_reject_confirmation()');
        }
        $tickets = $this->assertCleanScopeTickets();
        $fresh = $this->asAdminA(fn () => $this->dispatcher->reconcile($this->event, $this->order, $time));
        self::assertGreaterThan(count($tickets), count($this->assertCleanScopeTickets()));
        self::assertSame('reconciled', $fresh['code']);
        self::assertSame(1, $fresh['casUpdated']);
        self::assertNotSame($skipped['attemptId'], $fresh['attemptId']);
        self::assertSame($skipped['receiptId'], $fresh['receiptId']);
        self::assertSame([1, 1, 1, 3], array_values($this->receiverInbox->counts()));
        $this->assertCleanScopeTickets();
    }

    public function test_rotate_commits_before_get_write(): void
    {
        $time = $this->lostReply();
        [$get, $epoch] = $this->race($time, false, fn () => $this->rotate());
        self::assertSame('stale_epoch', $get['code']);
        self::assertSame(0, $get['casUpdated']);
        self::assertNull($this->row()->delivered_at);
        $fresh = $this->dispatcher->reconcile($this->event, $this->order, $time);
        self::assertSame($epoch, $fresh['epoch']);
        self::assertSame(1, $fresh['casUpdated']);
        self::assertSame($get['receiptId'], $fresh['receiptId']);
        self::assertNotSame($get['attemptId'], $fresh['attemptId']);
        self::assertSame([1, 1, 1, 2], array_values($this->receiverInbox->counts()));
        $this->assertCleanScopeTickets();
    }

    public function test_get_commits_before_rotate(): void
    {
        [$get, $epoch] = $this->race($this->lostReply(), true, fn () => $this->rotate());
        self::assertSame('reconciled', $get['code']);
        self::assertSame(1, $get['casUpdated']);
        self::assertNotSame($get['epoch'], $epoch);
        self::assertNotNull($this->row()->delivered_at);
        self::assertSame([1, 1, 1, 1], array_values($this->receiverInbox->counts()));
        $this->assertCleanScopeTickets();
    }

    public function test_two_gets_confirm_once(): void
    {
        $time = $this->lostReply();
        [$first, $second] = $this->race($time, true, fn () => $this->dispatcher->reconcile($this->event, $this->order, $time));
        self::assertSame(1, $first['casUpdated']);
        self::assertSame('delivered', $second['status']);
        self::assertSame('already_delivered', $second['code']);
        self::assertSame(0, $second['casUpdated']);
        self::assertSame($first['receiptId'], $second['receiptId']);
        self::assertSame([1, 1, 1, 2], array_values($this->receiverInbox->counts()));
        $this->assertCleanScopeTickets();
    }

    private function race(DateTimeImmutable $time, bool $getFirst, callable $compete): array
    {
        $parent = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
        $ready = $this->workDir.'/worker.pid';
        $result = $this->workDir.'/worker.json';
        $worker = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', __DIR__.'/outbox-epoch-worker.php'], getcwd());
        $worker->setInput(json_encode([
            'parent' => $parent, 'ready' => $ready, 'result' => $result, 'first' => $getFirst,
            'receiver' => config('storefront.receiver'), 'event' => $this->event, 'order' => $this->order,
            'time' => $time->format(DATE_ATOM),
        ], JSON_THROW_ON_ERROR));
        if (! $getFirst) {
            DB::beginTransaction();
            DB::table('dlv_installations')->where('installation_id', self::INSTALL)->lockForUpdate()->sole();
        }
        try {
            $worker->start();
            $deadline = microtime(true) + 10;
            do {
                $pid = is_file($ready) ? (int) file_get_contents($ready) : 0;
                if ($pid && ($getFirst || DB::selectOne('select pg_backend_pid() = any(pg_blocking_pids(?)) as blocked', [$pid])->blocked)) {
                    break;
                }
                self::assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
                if (microtime(true) >= $deadline) {
                    self::fail('No PostgreSQL lock contention observed.');
                }
                usleep(10000);
            } while (true);
            self::assertNotSame($parent, $pid);
            self::assertSame(1, $this->receiverInbox->counts()['getRequests']);
            $other = $compete();
            if (! $getFirst) {
                DB::commit();
            }
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            self::assertFileExists($result);
            $get = json_decode(file_get_contents($result), true, flags: JSON_THROW_ON_ERROR);
            $this->writeEvidence(__FUNCTION__.'-'.$this->name().'.json', json_encode([
                'parent' => $parent, 'worker' => $pid, 'eventId' => $this->event, 'time' => $time->format(DATE_ATOM),
                'getFirst' => $getFirst, 'code' => $get['code'], 'casUpdated' => $get['casUpdated'],
            ], JSON_THROW_ON_ERROR));

            return [$get, $other];
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker->stop(1);
        }
    }

    private function rotate(): string
    {
        $db = DB::connection();
        $marker = (new ReadInstallationMarker)->on($db);
        $closed = new ClosedRoute($marker->accountId, $marker->deploymentId, $marker->bindingId,
            $marker->bindingGeneration, $marker->accountIncarnation, $marker->restoreEpoch, 2, 3, 0);
        $reservation = new EpochReservation((string) Str::uuid(), $marker->installationId, $marker->accountId,
            $marker->deploymentId, 'restored', $marker->bindingGeneration + 1, 'second', bin2hex(random_bytes(32)), 0);

        return (new RotateRestoreEpoch)->apply($db, $closed, $reservation)->restoreEpoch;
    }

    private function lostReply(): DateTimeImmutable
    {
        $this->setReceiverFaults(['fixedNow' => $this->start->getTimestamp(), 'dropAfterCommit' => true]);
        self::assertSame(1, $this->dispatcher->relay(1, $this->start)['deferred']);
        $time = $this->start->modify('+31 seconds');
        $this->setReceiverFaults(['fixedNow' => $time->getTimestamp()]);
        $this->configureReceiver(enabled: false, paused: true);

        return $time;
    }

    private function assertUntouchedLease(): void
    {
        $row = $this->row();
        self::assertNull($row->delivered_at);
        self::assertNull($row->last_error);
        self::assertSame(1, (int) $row->attempts);
        self::assertEquals($this->start->modify('+300 seconds'), new DateTimeImmutable($row->available_at));
        $this->assertCleanScopeTickets();
    }

    private function row(): object
    {
        return DB::table('cmz_outbox_messages')->where('event_id', $this->event)->sole();
    }
}
