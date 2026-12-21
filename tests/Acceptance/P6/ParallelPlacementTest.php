<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Identity\IdempotencyKey;
use Commerz\Ports\Stock\Exceptions\InsufficientStock;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Facades\Sales;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\DisableMethod;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

require_once __DIR__ . '/ShopFixture.php';
require_once __DIR__ . '/ObservedPlacement.php';

/**
 * 2-process PostgreSQL concurrency probes for P6 (T04) over the working DeliveryMode::Shipping entry.
 *
 * Uses two independent PHP CLI processes with separate DB connections synchronized at a post-quote barrier,
 * across 20 clean runs per race (LastUnit and SameKeyConcurrency + LostReply).
 *
 * Note on synchronization boundary: unmodified Commerz d76f5652 exposes no deterministic internal barrier inside
 * OrderPlacement::checkout(); therefore each run asserts overlap_ms > 0, samples pg_stat_activity / pg_locks from
 * the coordinator connection while both workers execute, and hands off internal lock-boundary injection to T14.
 */
final class ParallelPlacementTest extends TestCase
{
    private const int RUNS = 20;

    /** @var list<string> */
    private const array LOCK_BOUNDARIES = [
        'prepare (read-only quote outside tx)',
        'tx begin (READ COMMITTED, lockTimeoutMs=3000)',
        'receipt claim (cmz_operation_receipts INSERT ON CONFLICT DO NOTHING)',
        'cart lock (cmz_carts FOR UPDATE)',
        'cart placement claim (cmz_cart_placements)',
        'order insert + number (cmz_orders)',
        'stock reserve (cmz_stock_levels FOR UPDATE)',
        'promotion usage consume',
        'announce / outbox (cmz_order_events, cmz_outbox_messages, CommittedEvents)',
        'cart convert (cmz_carts, no version increment in legacy path)',
        'receipt result store (cmz_operation_receipts UPDATE result)',
        'commit',
    ];

    private static Application $sharedApp;
    private Application $app;

    public static function setUpBeforeClass(): void
    {
        self::$sharedApp = ShopFixture::bootApplication();
    }

    protected function setUp(): void
    {
        $this->app = self::$sharedApp;
        ObservedPlacement::recordEnvironment($this->app);
    }

    public function test_last_unit_race_across_20_runs_with_two_processes(): void
    {
        $lockRows = [];
        $winnerFirstCount = 0;
        $totalPgSamples = 0;
        $runsWithLockWait = 0;
        $allWaitEvents = [];
        $allLockModes = [];
        $minOverlapMs = null;

        for ($run = 1; $run <= self::RUNS; $run++) {
            ShopFixture::resetDatabase();
            $fixture = ShopFixture::build();

            $cartA = $fixture->createCartWithItem($fixture->mugV1, 1);
            $fixture->selectCourierWithSyntheticAddress($cartA->id);
            $quoteA = Sales::carts()->quote($cartA->id);

            $cartB = $fixture->createCartWithItem($fixture->mugV1, 1);
            $fixture->selectCourierWithSyntheticAddress($cartB->id);
            $quoteB = Sales::carts()->quote($cartB->id);

            // Alternate which cart is assigned to worker 1 vs worker 2 across runs.
            $firstIsA = ($run % 2) === 1;
            $w1 = $firstIsA
                ? ['cart' => $cartA->id->value, 'key' => "p6-last-unit-{$run}-A", 'total' => $quoteA->total->amountMinor]
                : ['cart' => $cartB->id->value, 'key' => "p6-last-unit-{$run}-B", 'total' => $quoteB->total->amountMinor];
            $w2 = $firstIsA
                ? ['cart' => $cartB->id->value, 'key' => "p6-last-unit-{$run}-B", 'total' => $quoteB->total->amountMinor]
                : ['cart' => $cartA->id->value, 'key' => "p6-last-unit-{$run}-A", 'total' => $quoteA->total->amountMinor];

            [$r1, $r2, $pgObs] = $this->runBarrierPair($w1, $w2);

            self::assertNotSame($r1['pgPid'], $r2['pgPid'], "Run {$run}: workers must use distinct PG connections.");
            self::assertGreaterThan(0, $r1['pgPid']);
            self::assertGreaterThan(0, $r2['pgPid']);

            $overlapNs = max(0, min($r1['finishedAtNs'], $r2['finishedAtNs']) - max($r1['startedAtNs'], $r2['startedAtNs']));
            $overlapMs = round($overlapNs / 1_000_000, 3);
            self::assertGreaterThan(0.0, $overlapMs, "Run {$run}: two worker processes must have overlap_ms > 0.");
            $minOverlapMs = $minOverlapMs === null ? $overlapMs : min($minOverlapMs, $overlapMs);

            $outcomes = [$r1['outcome'], $r2['outcome']];
            sort($outcomes);
            self::assertSame(['error', 'ok'], $outcomes, "Run {$run}: expected 1 ok and 1 InsufficientStock.");

            $winner = $r1['outcome'] === 'ok' ? $r1 : $r2;
            $loser = $r1['outcome'] === 'error' ? $r1 : $r2;

            if ($winner['workerId'] === '1') {
                $winnerFirstCount++;
            }

            self::assertSame(InsufficientStock::class, $loser['exceptionClass'], "Run {$run}: loser must fail with InsufficientStock.");
            self::assertSame('stock.insufficient_stock', $loser['exceptionCode'], "Run {$run}: loser exception code.");
            self::assertNotNull($winner['orderId']);

            $state = ObservedPlacement::captureState($fixture);
            self::assertSame(1, $state['onHand'], "Run {$run}: onHand");
            self::assertSame(1, $state['reserved'], "Run {$run}: reserved");
            self::assertSame(0, $state['available'], "Run {$run}: available");
            self::assertSame(1, $state['ordersCount'], "Run {$run}: ordersCount");
            self::assertSame(1, $state['cartPlacementsCount'], "Run {$run}: cartPlacementsCount");
            self::assertSame(1, $state['reservationsCount'], "Run {$run}: reservationsCount");
            self::assertSame(1, $state['outboxOrderPlacedCount'], "Run {$run}: outboxOrderPlacedCount");

            $winnerCart = Sales::carts()->find(new CartId($winner['cartId']));
            $loserCart = Sales::carts()->find(new CartId($loser['cartId']));
            self::assertSame(CartState::Converted, $winnerCart->state);
            self::assertSame(CartState::Open, $loserCart->state);

            $totalPgSamples += $pgObs['samples'];
            if ($pgObs['lockWaits'] > 0) {
                $runsWithLockWait++;
            }
            $allWaitEvents = array_values(array_unique(array_merge($allWaitEvents, $pgObs['waitEvents'])));
            $allLockModes = array_values(array_unique(array_merge($allLockModes, $pgObs['lockModes'])));

            $lockRows[] = [
                'case' => 'LastUnit',
                'profile' => ObservedPlacement::profileLabel($this->app),
                'run' => $run,
                'pid1' => $r1['pgPid'],
                'pid2' => $r2['pgPid'],
                'w1_outcome' => $r1['outcome'],
                'w2_outcome' => $r2['outcome'],
                'w1_duration_ms' => round(($r1['finishedAtNs'] - $r1['startedAtNs']) / 1_000_000, 3),
                'w2_duration_ms' => round(($r2['finishedAtNs'] - $r2['startedAtNs']) / 1_000_000, 3),
                'overlap_ms' => $overlapMs,
                'pg_samples' => $pgObs['samples'],
                'lock_waits_observed' => $pgObs['lockWaits'],
                'wait_events' => implode('|', $pgObs['waitEvents']),
                'ungranted_locks' => $pgObs['ungrantedLocks'],
                'lock_modes' => implode('|', $pgObs['lockModes']),
                'internal_barrier_available' => 'false',
                'orders' => $state['ordersCount'],
                'reserved' => $state['reserved'],
                'available' => $state['available'],
            ];
        }

        ObservedPlacement::appendLocks($lockRows);
        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'LastUnit20Runs',
            'stage' => 'race',
            'owner' => 'baseline_pass_shipping_entry',
            'runs' => self::RUNS,
            'winnerWorker1Count' => $winnerFirstCount,
            'winnerWorker2Count' => self::RUNS - $winnerFirstCount,
            'overlappingRuns' => count(array_filter($lockRows, static fn (array $r): bool => $r['overlap_ms'] > 0)),
            'minOverlapMs' => $minOverlapMs,
            'internalBarrierAvailable' => false,
            'barrierScope' => 'external_post_quote_process_barrier',
            'lockBoundaries' => self::LOCK_BOUNDARIES,
            'totalPgSamples' => $totalPgSamples,
            'runsWithObservedLockWait' => $runsWithLockWait,
            'observedWaitEvents' => $allWaitEvents,
            'observedLockModes' => $allLockModes,
            'handoffSyncPointForT14' => 'Inject deterministic pause before stock reserve (cmz_stock_levels FOR UPDATE) and before commit inside OrderPlacement/MultiOrderPlacementCoordinator.',
        ]);
    }

    public function test_same_key_concurrent_replay_across_20_runs_and_method_disable(): void
    {
        $lockRows = [];
        $totalPgSamples = 0;
        $runsWithLockWait = 0;
        $allWaitEvents = [];
        $allLockModes = [];
        $minOverlapMs = null;

        for ($run = 1; $run <= self::RUNS; $run++) {
            ShopFixture::resetDatabase();
            $fixture = ShopFixture::build();

            $cart = $fixture->createCartWithItem($fixture->mugV1, 1);
            $fixture->selectCourierWithSyntheticAddress($cart->id);
            $quote = Sales::carts()->quote($cart->id);

            $key = "p6-same-key-{$run}";
            $payload = ['cart' => $cart->id->value, 'key' => $key, 'total' => $quote->total->amountMinor];
            [$r1, $r2, $pgObs] = $this->runBarrierPair($payload, $payload);

            self::assertNotSame($r1['pgPid'], $r2['pgPid']);

            $overlapNs = max(0, min($r1['finishedAtNs'], $r2['finishedAtNs']) - max($r1['startedAtNs'], $r2['startedAtNs']));
            $overlapMs = round($overlapNs / 1_000_000, 3);
            self::assertGreaterThan(0.0, $overlapMs, "Run {$run}: same-key workers must have overlap_ms > 0.");
            $minOverlapMs = $minOverlapMs === null ? $overlapMs : min($minOverlapMs, $overlapMs);

            self::assertSame('ok', $r1['outcome'], "Run {$run} w1 error: " . ($r1['exceptionMessage'] ?? ''));
            self::assertSame('ok', $r2['outcome'], "Run {$run} w2 error: " . ($r2['exceptionMessage'] ?? ''));
            self::assertSame($r1['orderId'], $r2['orderId'], "Run {$run}: concurrent same-key requests must return identical orderId.");

            // Simulate lost reply after method disable -> 3rd replay returns exact same orderId.
            Shipping::methods()->disable(new DisableMethod($fixture->courierMethodId));
            $replayed = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, IdempotencyKey::of($key)));
            self::assertSame($r1['orderId'], $replayed->id->value);

            $state = ObservedPlacement::captureState($fixture, Sales::carts()->find($cart->id));
            self::assertSame(1, $state['onHand']);
            self::assertSame(1, $state['reserved']);
            self::assertSame(0, $state['available']);
            self::assertSame(1, $state['ordersCount']);
            self::assertSame(1, $state['cartPlacementsCount']);
            self::assertSame(1, $state['reservationsCount']);
            self::assertSame(1, $state['outboxOrderPlacedCount']);

            $totalPgSamples += $pgObs['samples'];
            if ($pgObs['lockWaits'] > 0) {
                $runsWithLockWait++;
            }
            $allWaitEvents = array_values(array_unique(array_merge($allWaitEvents, $pgObs['waitEvents'])));
            $allLockModes = array_values(array_unique(array_merge($allLockModes, $pgObs['lockModes'])));

            $lockRows[] = [
                'case' => 'SameKeyLostReply',
                'profile' => ObservedPlacement::profileLabel($this->app),
                'run' => $run,
                'pid1' => $r1['pgPid'],
                'pid2' => $r2['pgPid'],
                'w1_outcome' => $r1['outcome'],
                'w2_outcome' => $r2['outcome'],
                'w1_duration_ms' => round(($r1['finishedAtNs'] - $r1['startedAtNs']) / 1_000_000, 3),
                'w2_duration_ms' => round(($r2['finishedAtNs'] - $r2['startedAtNs']) / 1_000_000, 3),
                'overlap_ms' => $overlapMs,
                'pg_samples' => $pgObs['samples'],
                'lock_waits_observed' => $pgObs['lockWaits'],
                'wait_events' => implode('|', $pgObs['waitEvents']),
                'ungranted_locks' => $pgObs['ungrantedLocks'],
                'lock_modes' => implode('|', $pgObs['lockModes']),
                'internal_barrier_available' => 'false',
                'orders' => $state['ordersCount'],
                'reserved' => $state['reserved'],
                'available' => $state['available'],
            ];
        }

        ObservedPlacement::appendLocks($lockRows);
        ObservedPlacement::appendCase($this->app, [
            'caseId' => 'SameKeyLostReply20Runs',
            'stage' => 'race',
            'owner' => 'baseline_pass_shipping_entry',
            'runs' => self::RUNS,
            'overlappingRuns' => count(array_filter($lockRows, static fn (array $r): bool => $r['overlap_ms'] > 0)),
            'minOverlapMs' => $minOverlapMs,
            'internalBarrierAvailable' => false,
            'barrierScope' => 'external_post_quote_process_barrier',
            'lockBoundaries' => self::LOCK_BOUNDARIES,
            'totalPgSamples' => $totalPgSamples,
            'runsWithObservedLockWait' => $runsWithLockWait,
            'observedWaitEvents' => $allWaitEvents,
            'observedLockModes' => $allLockModes,
            'handoffSyncPointForT14' => 'Inject deterministic pause after receipt claim (cmz_operation_receipts) while second worker enters OperationReceipts::once().',
        ]);
    }

    /**
     * @param  array{cart: string, key: string, total: int}  $w1
     * @param  array{cart: string, key: string, total: int}  $w2
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array{samples: int, lockWaits: int, ungrantedLocks: int, waitEvents: list<string>, lockModes: list<string>}}
     */
    private function runBarrierPair(array $w1, array $w2): array
    {
        $barrierDir = sys_get_temp_dir() . '/p6-barrier-' . bin2hex(random_bytes(6));
        mkdir($barrierDir, 0775, true);

        $p1 = null;
        $p2 = null;
        try {
            $p1 = $this->startWorker('1', $barrierDir, $w1);
            $p2 = $this->startWorker('2', $barrierDir, $w2);

            $deadline = hrtime(true) + 15_000_000_000;
            while (! is_file($barrierDir . '/ready.1') || ! is_file($barrierDir . '/ready.2')) {
                $p1->checkTimeout();
                $p2->checkTimeout();
                if (! $p1->isRunning() && ! is_file($barrierDir . '/ready.1')) {
                    throw new RuntimeException('Worker 1 exited before barrier: ' . $p1->getErrorOutput() . $p1->getOutput());
                }
                if (! $p2->isRunning() && ! is_file($barrierDir . '/ready.2')) {
                    throw new RuntimeException('Worker 2 exited before barrier: ' . $p2->getErrorOutput() . $p2->getOutput());
                }
                if (hrtime(true) > $deadline) {
                    throw new RuntimeException('Timeout waiting for workers at barrier.');
                }
                usleep(1000);
            }

            $ready1 = json_decode((string) file_get_contents($barrierDir . '/ready.1'), true, flags: JSON_THROW_ON_ERROR);
            $ready2 = json_decode((string) file_get_contents($barrierDir . '/ready.2'), true, flags: JSON_THROW_ON_ERROR);
            $pid1 = (int) ($ready1['pgPid'] ?? 0);
            $pid2 = (int) ($ready2['pgPid'] ?? 0);

            file_put_contents($barrierDir . '/go', "go\n");

            $pgObs = $this->samplePgActivityAndLocks($p1, $p2, $pid1, $pid2);

            $p1->wait();
            $p2->wait();

            if (! $p1->isSuccessful()) {
                throw new RuntimeException('Worker 1 failed: ' . $p1->getErrorOutput() . $p1->getOutput());
            }
            if (! $p2->isSuccessful()) {
                throw new RuntimeException('Worker 2 failed: ' . $p2->getErrorOutput() . $p2->getOutput());
            }

            return [
                json_decode(trim($p1->getOutput()), true, flags: JSON_THROW_ON_ERROR),
                json_decode(trim($p2->getOutput()), true, flags: JSON_THROW_ON_ERROR),
                $pgObs,
            ];
        } finally {
            foreach ([$p1, $p2] as $proc) {
                if ($proc instanceof Process && $proc->isRunning()) {
                    $proc->stop(1);
                }
            }
            foreach (glob($barrierDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($barrierDir);
        }
    }

    /**
     * Polls pg_stat_activity and pg_locks for both worker backend PIDs while they execute place().
     *
     * @return array{samples: int, lockWaits: int, ungrantedLocks: int, waitEvents: list<string>, lockModes: list<string>}
     */
    private function samplePgActivityAndLocks(Process $p1, Process $p2, int $pid1, int $pid2): array
    {
        $samples = 0;
        $lockWaits = 0;
        $ungrantedLocks = 0;
        $waitEvents = [];
        $lockModes = [];

        while ($p1->isRunning() || $p2->isRunning()) {
            $p1->checkTimeout();
            $p2->checkTimeout();
            if ($pid1 > 0 && $pid2 > 0) {
                try {
                    $activity = DB::select(
                        'SELECT pid, state, wait_event_type, wait_event FROM pg_stat_activity WHERE pid IN (?, ?)',
                        [$pid1, $pid2],
                    );
                    $samples++;
                    foreach ($activity as $row) {
                        $waitType = $row->wait_event_type ?? null;
                        $waitEvent = $row->wait_event ?? null;
                        if ($waitType === 'Lock' && is_string($waitEvent) && $waitEvent !== '') {
                            $lockWaits++;
                            $waitEvents[$waitType . ':' . $waitEvent] = true;
                        }
                    }

                    $locks = DB::select(
                        'SELECT locktype, mode, granted FROM pg_locks WHERE pid IN (?, ?) AND (NOT granted OR locktype IN (\'transactionid\', \'tuple\'))',
                        [$pid1, $pid2],
                    );
                    foreach ($locks as $lock) {
                        if (isset($lock->mode) && is_string($lock->mode)) {
                            $lockModes[$lock->mode] = true;
                        }
                        if (isset($lock->granted) && ! $lock->granted) {
                            $ungrantedLocks++;
                        }
                    }
                } catch (Throwable) {
                    // Ignore transient or restricted catalog view errors; overlap_ms remains strictly enforced.
                }
            }

            usleep(500);
        }

        return [
            'samples' => $samples,
            'lockWaits' => $lockWaits,
            'ungrantedLocks' => $ungrantedLocks,
            'waitEvents' => array_keys($waitEvents),
            'lockModes' => array_keys($lockModes),
        ];
    }

    /**
     * @param  array{cart: string, key: string, total: int}  $spec
     */
    private function startWorker(string $workerId, string $barrierDir, array $spec): Process
    {
        $process = new Process(
            [
                PHP_BINARY,
                __DIR__ . '/worker.php',
                $workerId,
                $barrierDir,
                $spec['cart'],
                (string) $spec['total'],
                ShopFixture::CURRENCY,
                $spec['key'],
            ],
            getcwd() ?: null,
        );
        $process->setTimeout(30);
        $process->start();

        return $process;
    }
}
