<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use DateTimeImmutable;
use FlexStore\Storefront\Events\OutboxDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RetryTestCase;
use Tests\Support\RetryTimeline;

require_once dirname(__DIR__, 2).'/Support/RetryTestCase.php';

final class RetryTimelineTest extends RetryTestCase
{
    public static function midnightCases(): array
    {
        return [
            'before UTC midnight, clean DB 1' => [-45, 0],
            'before UTC midnight, clean DB 2' => [-45, 1],
            'after UTC midnight, clean DB 1' => [15, 0],
            'after UTC midnight, clean DB 2' => [15, 1],
        ];
    }

    #[DataProvider('midnightCases')]
    public function test_fresh_events_across_midnight_and_after_b0(int $offset, int $cleanRun): void
    {
        self::assertSame(17, (int) DB::selectOne("SELECT current_setting('server_version_num')::int / 10000 AS major")->major);
        $refs = $this->installDemo();
        $dispatcher = app(OutboxDispatcher::class);
        // A future midnight keeps both sides after the real insertion and the obsolete constants.
        $floor = max(RetryTimeline::databaseNow(), new DateTimeImmutable('2026-12-18T00:00:00Z'));
        $midnight = $floor->modify('+2 days')->setTime(0, 0);
        $anchor = $midnight->modify(($offset < 0 ? '' : '+').$offset.' seconds');
        $evidence = [];

        // Each data set uses the normal fixture setup to reset both owner schemas and receiver.
        $outcomes = [];
        $b0Lsn = null;
        for ($eventNumber = 0; $eventNumber < 2; $eventNumber++) {
            if ($eventNumber > 0) {
                // Fresh checkout after the WAL checkpoint B0; T18 I exercises release rollback/recovery.
                // No outbox inserts or updates by the test.
                Inventory::stock()->receive(new ReceiveStock(new StockItemId($refs->item), new LocationId($refs->location), 1));
            }
            $flow = $this->prepareQuotedOrder(bin2hex(random_bytes(32)));
            $placed = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())
                ->assertStatus(201)->json();
            $row = DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$placed['orderId'])->first();
            self::assertNotNull($row);
            $eventId = (string) $row->event_id;
            $t0 = RetryTimeline::forEvent($eventId, $anchor->modify('+'.($eventNumber * 420).' seconds'));
            self::assertSame('UTC', $t0->getTimezone()->getName());
            self::assertSame('000000', $t0->format('u'));
            $before = $this->receiverInbox->counts();
            // Control: a clock before the persisted row misses the initial claim without a request.
            self::assertSame(0, $dispatcher->relay(10, (new DateTimeImmutable((string) $row->available_at))->modify('-1 second'))['claimed']);
            self::assertSame($before, $this->receiverInbox->counts());
            self::assertSame($row->available_at, DB::table('cmz_outbox_messages')->where('event_id', $eventId)->value('available_at'));
            $this->setReceiverFaults(['dropAfterCommit' => true, 'fixedNow' => $t0->getTimestamp()]);
            $a1 = $dispatcher->relay(10, $t0);
            self::assertSame(1, $a1['claimed']);
            self::assertSame(1, $a1['deferred']);
            self::assertSame(30, $a1['outcomes'][0]['delaySeconds']);
            $retryAt = new DateTimeImmutable((string) DB::table('cmz_outbox_messages')->where('event_id', $eventId)->value('available_at'));
            self::assertGreaterThan(new DateTimeImmutable('2026-12-18T00:00:00Z'), $retryAt);
            if ($offset < 0 && $eventNumber === 0) {
                self::assertLessThan($midnight, $retryAt);
            } else {
                self::assertGreaterThan($midnight, $retryAt);
            }
            $afterFirst = $this->receiverInbox->counts();
            self::assertSame(0, $dispatcher->relay(10, new DateTimeImmutable('2026-12-17T18:00:00Z'))['claimed']);
            self::assertSame($afterFirst, $this->receiverInbox->counts());
            $receipt = $this->receiverInbox->find(self::SOURCE, $eventId);
            self::assertNotNull($receipt);
            self::assertSame(0, $dispatcher->relay(10, $t0->modify('+29 seconds'))['claimed']);
            $t30 = $t0->modify('+30 seconds');
            $this->setReceiverFaults(['fixedNow' => $t30->getTimestamp()]);
            $a2 = $dispatcher->relay(10, $t30);
            self::assertSame(1, $a2['delivered']);
            self::assertSame($receipt->receiptId, $a2['outcomes'][0]['receiptId']);
            $after = $this->receiverInbox->counts();
            $delta = array_map(static fn (int $v, int $b): int => $v - $b, array_values($after), array_values($before));
            self::assertSame([1, 1, 1, 1], $delta, 'One inbox, effect, POST and GET per event.');
            if ($eventNumber === 0) {
                $b0Lsn = (string) DB::selectOne('SELECT pg_current_wal_lsn()::text AS lsn')->lsn;
            } else {
                self::assertGreaterThan(0, (int) DB::selectOne('SELECT pg_wal_lsn_diff(pg_current_wal_lsn(), ?::pg_lsn) AS bytes', [$b0Lsn])->bytes);
            }
            $outcomes[] = $delta;
            $evidence[] = ['cleanRun' => $cleanRun, 'afterB0' => $eventNumber === 1, 'b0Lsn' => $b0Lsn, 'eventId' => $eventId,
                'availableAt' => $row->available_at, 't0' => $t0->format('Y-m-d\TH:i:sP'), 'receiptId' => $receipt->receiptId, 'counts' => $delta];
        }
        self::assertSame($outcomes[0], $outcomes[1]);
        $this->assertCleanScopeTickets();
        $this->writeEvidence('retry-timeline-'.($offset < 0 ? 'before' : 'after').'-'.$cleanRun.'.json', json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    public function test_exact_backoff_and_expired_third_lease_never_sends_fourth_request(): void
    {
        $this->installDemo();
        $flow = $this->prepareQuotedOrder();
        $placed = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())->assertStatus(201)->json();
        $eventId = (string) DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$placed['orderId'])->value('event_id');
        $t0 = RetryTimeline::forEvent($eventId);
        $dispatcher = app(OutboxDispatcher::class);
        $this->setReceiverFaults(['postStatus' => 503, 'getStatus' => 503, 'fixedNow' => $t0->getTimestamp()]);
        self::assertSame(30, $dispatcher->relay(10, $t0)['outcomes'][0]['delaySeconds']);
        self::assertSame(0, $dispatcher->relay(10, $t0->modify('+29 seconds'))['claimed']);
        $t30 = $t0->modify('+30 seconds');
        $this->setReceiverFaults(['postStatus' => 503, 'getStatus' => 503, 'fixedNow' => $t30->getTimestamp()]);
        self::assertSame(60, $dispatcher->relay(10, $t30)['outcomes'][0]['delaySeconds']);
        self::assertSame(0, $dispatcher->relay(10, $t30->modify('+59 seconds'))['claimed']);
        $third = $t30->modify('+60 seconds');
        $before = $this->receiverInbox->counts();
        self::assertSame(1, $dispatcher->relay(10, $third, simulateCrashAfterClaim: static fn (): bool => true)['crashed']);
        self::assertSame(0, $dispatcher->relay(10, $third->modify('+299 seconds'))['claimed']);
        self::assertNotSame('infinity', DB::table('cmz_outbox_messages')->where('event_id', $eventId)->value('available_at'));
        $expired = $dispatcher->relay(10, $third->modify('+300 seconds'));
        self::assertSame(0, $expired['claimed']);
        self::assertSame($eventId, $expired['reaped'][0]['eventId']);
        $row = DB::table('cmz_outbox_messages')->where('event_id', $eventId)->first();
        self::assertSame(3, (int) $row->attempts);
        self::assertSame('infinity', $row->available_at);
        self::assertSame('lease_exhausted_needs_review', $row->last_error);
        self::assertSame(0, $dispatcher->relay(10, $third->modify('+1000 seconds'))['claimed']);
        self::assertSame($before, $this->receiverInbox->counts());
        $this->assertCleanScopeTickets();
    }
}
