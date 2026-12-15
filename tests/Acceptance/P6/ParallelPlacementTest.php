<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\P6;

use Commerz\Ports\Stock\Exceptions\InsufficientStock;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Facades\Sales;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\DisableMethod;
use Commerz\Identity\IdempotencyKey;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/ShopFixture.php';
require_once __DIR__ . '/ObservedPlacement.php';

/**
 * 2-process PostgreSQL concurrency probes for P6 (T04) over the working DeliveryMode::Shipping entry.
 *
 * Uses two independent PHP CLI processes with separate DB connections synchronized at a post-quote barrier,
 * across 20 clean runs per race (LastUnit and SameKeyConcurrency + LostReply).
 */
final class ParallelPlacementTest extends TestCase
{
    private const int RUNS = 20;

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

            [$r1, $r2] = $this->runBarrierPair($w1, $w2);

            self::assertNotSame($r1['pgPid'], $r2['pgPid'], "Run {$run}: workers must use distinct PG connections.");
            self::assertGreaterThan(0, $r1['pgPid']);
            self::assertGreaterThan(0, $r2['pgPid']);

            $outcomes = [$r1['outcome'], $r2['outcome']];
            sort($outcomes);
            self::assertSame(['error', 'ok'], $outcomes, "Run {$run}: expected 1 ok and 1 InsufficientStock.");

            $winner = $r1['outcome'] === 'ok' ? $r1 : $r2;
            $loser = $r1['outcome'] === 'error' ? $r1 : $r2;

            if ($winner['workerId'] === '1') {
                $winnerFirstCount++;
            }

            self::assertSame(InsufficientStock::class, $loser['exceptionClass'], "Run {$run}: loser must fail with InsufficientStock.");
            self::assertNotNull($winner['orderId']);

            $state = ObservedPlacement::captureState($fixture);
            self::assertSame(1, $state['onHand'], "Run {$run}: onHand");
            self::assertSame(1, $state['reserved'], "Run {$run}: reserved");
            self::assertSame(0, $state['available'], "Run {$run}: available");
            self::assertSame(1, $state['ordersCount'], "Run {$run}: ordersCount");
            self::assertSame(1, $state['cartPlacementsCount'], "Run {$run}: cartPlacementsCount");
            self::assertSame(1, $state['reservationsCount'], "Run {$run}: reservationsCount");
            self::assertSame(1, $state['outboxOrderPlacedCount'], "Run {$run}: outboxOrderPlacedCount");

            $winnerCart = Sales::carts()->find(new \Commerz\Sales\Carts\Data\CartId($winner['cartId']));
            $loserCart = Sales::carts()->find(new \Commerz\Sales\Carts\Data\CartId($loser['cartId']));
            self::assertSame(CartState::Converted, $winnerCart->state);
            self::assertSame(CartState::Open, $loserCart->state);

            $overlapNs = max(0, min($r1['finishedAtNs'], $r2['finishedAtNs']) - max($r1['startedAtNs'], $r2['startedAtNs']));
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
                'overlap_ms' => round($overlapNs / 1_000_000, 3),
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
        ]);
    }

    public function test_same_key_concurrent_replay_across_20_runs_and_method_disable(): void
    {
        $lockRows = [];

        for ($run = 1; $run <= self::RUNS; $run++) {
            ShopFixture::resetDatabase();
            $fixture = ShopFixture::build();

            $cart = $fixture->createCartWithItem($fixture->mugV1, 1);
            $fixture->selectCourierWithSyntheticAddress($cart->id);
            $quote = Sales::carts()->quote($cart->id);

            $key = "p6-same-key-{$run}";
            $payload = ['cart' => $cart->id->value, 'key' => $key, 'total' => $quote->total->amountMinor];
            [$r1, $r2] = $this->runBarrierPair($payload, $payload);

            self::assertNotSame($r1['pgPid'], $r2['pgPid']);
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

            $overlapNs = max(0, min($r1['finishedAtNs'], $r2['finishedAtNs']) - max($r1['startedAtNs'], $r2['startedAtNs']));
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
                'overlap_ms' => round($overlapNs / 1_000_000, 3),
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
        ]);
    }

    /**
     * @param  array{cart: string, key: string, total: int}  $w1
     * @param  array{cart: string, key: string, total: int}  $w2
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runBarrierPair(array $w1, array $w2): array
    {
        $barrierDir = sys_get_temp_dir() . '/p6-barrier-' . bin2hex(random_bytes(6));
        mkdir($barrierDir, 0775, true);

        try {
            $p1 = $this->startWorker('1', $barrierDir, $w1);
            $p2 = $this->startWorker('2', $barrierDir, $w2);

            $deadline = hrtime(true) + 15_000_000_000;
            while (! is_file($barrierDir . '/ready.1') || ! is_file($barrierDir . '/ready.2')) {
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

            file_put_contents($barrierDir . '/go', "go\n");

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
            ];
        } finally {
            foreach (glob($barrierDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($barrierDir);
        }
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
