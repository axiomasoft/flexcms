<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/StoreTestCase.php';

/**
 * J08 §4: 20× concurrent race verification on TWO independent PG 17 connections
 * with deterministic file barriers:
 *   1. Two carts racing for stock 1 -> exactly 1 winner, 0 oversell.
 *   2. Two concurrent confirm calls with the same idempotency key -> 1 order, 1 reserve, 1 outbox event, cart v4 (receipt v3).
 *   3. Parallel priority price insert under SaleTermsGuard (1129142785, 1) serialized cleanly.
 */
final class ConfirmedCheckoutRacesTest extends StoreTestCase
{
    public function test_twenty_concurrent_two_cart_races_on_stock_one(): void
    {
        $workerScript = __DIR__.'/checkout_race_worker.php';
        $iterations = 20;

        for ($i = 1; $i <= $iterations; $i++) {
            $item = $this->mugV1Item ?? throw new \LogicException;
            $location = $this->locationId ?? throw new \LogicException;
            $sellable = $this->mugV1 ?? throw new \LogicException;

            // Freshly ensure available stock = 1 by using a dedicated variant/stock?
            // Each iteration creates its own physical cart pair; reset reservations via stock receipt of +1 on iteration > 1
            // so available stock before each race is strictly 1!
            $levelBefore = Inventory::stock()->level($item, $location);
            if ($levelBefore->available < 1) {
                Inventory::stock()->receive(new ReceiveStock($item, $location, 1 - $levelBefore->available));
            }
            self::assertSame(1, Inventory::stock()->level($item, $location)->available, "Iteration {$i}: stock must start at 1.");

            $cartA = $this->preparePhysicalPickupCart('p1', $sellable);
            $cartB = $this->preparePhysicalPickupCart('p1', $sellable);
            $offerA = $this->quoteCart($cartA);
            $offerB = $this->quoteCart($cartB);

            $ordersBefore = DB::table('cmz_orders')->count();
            $outboxBefore = DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count();
            $reservesBefore = DB::table('cmz_stock_reservations')->where('state', 'active')->count();

            $barrierDir = $this->makeBarrierDir();
            try {
                $results = $this->runTwoWorkers($workerScript, [
                    [
                        'mode' => 'confirm',
                        'schema' => $this->schemaName,
                        'workerId' => 'A',
                        'barrierDir' => $barrierDir,
                        'cartId' => $cartA->id->value,
                        'offerId' => $offerA->offerId,
                        'cartVersion' => $cartA->version,
                        'termsHash' => $offerA->termsHash,
                        'totalMinor' => self::UNIT_PRICE_MINOR,
                        'currency' => self::CURRENCY,
                        'idempotencyKey' => 'race-stock-'.$i.'-a',
                        'scopeRef' => self::INSTALL_ID.'/'.self::SITE_ID,
                        'subjectRef' => $this->guestSubjectHash(),
                        'aliases' => [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
                    ],
                    [
                        'mode' => 'confirm',
                        'schema' => $this->schemaName,
                        'workerId' => 'B',
                        'barrierDir' => $barrierDir,
                        'cartId' => $cartB->id->value,
                        'offerId' => $offerB->offerId,
                        'cartVersion' => $cartB->version,
                        'termsHash' => $offerB->termsHash,
                        'totalMinor' => self::UNIT_PRICE_MINOR,
                        'currency' => self::CURRENCY,
                        'idempotencyKey' => 'race-stock-'.$i.'-b',
                        'scopeRef' => self::INSTALL_ID.'/'.self::SITE_ID,
                        'subjectRef' => $this->guestSubjectHash(),
                        'aliases' => [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
                    ],
                ]);
            } finally {
                $this->removeBarrierDir($barrierDir);
            }

            $placed = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'placed'));
            $rejected = array_values(array_filter($results, static fn (array $r): bool => $r['rejectionCode'] === 'insufficient_stock'));

            self::assertCount(1, $placed, "Iteration {$i}: expected exactly 1 winner: ".json_encode($results));
            self::assertCount(1, $rejected, "Iteration {$i}: expected exactly 1 insufficient_stock loser: ".json_encode($results));
            self::assertSame($ordersBefore + 1, DB::table('cmz_orders')->count());
            self::assertSame($outboxBefore + 1, DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count());
            self::assertSame($reservesBefore + 1, DB::table('cmz_stock_reservations')->where('state', 'active')->count());
            self::assertSame(0, Inventory::stock()->level($item, $location)->available);
        }
    }

    public function test_twenty_concurrent_same_idempotency_key_races_produce_single_order_and_cart_v4(): void
    {
        $workerScript = __DIR__.'/checkout_race_worker.php';
        $iterations = 20;

        for ($i = 1; $i <= $iterations; $i++) {
            $item = $this->mugV1Item ?? throw new \LogicException;
            $location = $this->locationId ?? throw new \LogicException;
            $level = Inventory::stock()->level($item, $location);
            if ($level->available < 1) {
                Inventory::stock()->receive(new ReceiveStock($item, $location, 1 - $level->available));
            }

            $cart = $this->preparePhysicalPickupCart('p1');
            self::assertSame(3, $cart->version);
            $offer = $this->quoteCart($cart);
            $idemKey = 'race-idem-'.$i;

            $ordersBefore = DB::table('cmz_orders')->count();
            $outboxBefore = DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count();
            $reservesBefore = DB::table('cmz_stock_reservations')->where('state', 'active')->count();

            $barrierDir = $this->makeBarrierDir();
            try {
                $results = $this->runTwoWorkers($workerScript, [
                    [
                        'mode' => 'confirm',
                        'schema' => $this->schemaName,
                        'workerId' => 'A',
                        'barrierDir' => $barrierDir,
                        'cartId' => $cart->id->value,
                        'offerId' => $offer->offerId,
                        'cartVersion' => 3,
                        'termsHash' => $offer->termsHash,
                        'totalMinor' => self::UNIT_PRICE_MINOR,
                        'currency' => self::CURRENCY,
                        'idempotencyKey' => $idemKey,
                        'scopeRef' => self::INSTALL_ID.'/'.self::SITE_ID,
                        'subjectRef' => $this->guestSubjectHash(),
                        'aliases' => [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
                    ],
                    [
                        'mode' => 'confirm',
                        'schema' => $this->schemaName,
                        'workerId' => 'B',
                        'barrierDir' => $barrierDir,
                        'cartId' => $cart->id->value,
                        'offerId' => $offer->offerId,
                        'cartVersion' => 3,
                        'termsHash' => $offer->termsHash,
                        'totalMinor' => self::UNIT_PRICE_MINOR,
                        'currency' => self::CURRENCY,
                        'idempotencyKey' => $idemKey,
                        'scopeRef' => self::INSTALL_ID.'/'.self::SITE_ID,
                        'subjectRef' => $this->guestSubjectHash(),
                        'aliases' => [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
                    ],
                ]);
            } finally {
                $this->removeBarrierDir($barrierDir);
            }

            self::assertSame('placed', $results[0]['status']);
            self::assertSame('placed', $results[1]['status']);
            self::assertSame($results[0]['orderId'], $results[1]['orderId'], "Iteration {$i}: both must return same orderId.");
            self::assertSame(3, $results[0]['cartVersion']);
            self::assertSame(3, $results[1]['cartVersion']);
            self::assertSame(4, $results[0]['convertedCartVersion']);
            self::assertSame(4, $results[1]['convertedCartVersion']);
            self::assertSame(4, (int) DB::table('cmz_carts')->where('id', $cart->id->value)->value('version'));
            self::assertSame($ordersBefore + 1, DB::table('cmz_orders')->count());
            self::assertSame($outboxBefore + 1, DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count());
            self::assertSame($reservesBefore + 1, DB::table('cmz_stock_reservations')->where('state', 'active')->count());
            self::assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['replayed'] === true)));
        }
    }

    public function test_twenty_concurrent_priority_price_insert_races_serialize_under_sale_terms_guard(): void
    {
        $workerScript = __DIR__.'/checkout_race_worker.php';
        $iterations = 20;
        $sellable = $this->mugV1 ?? throw new \LogicException;

        // Verify advisory lock pair matches golden vector (1129142785, 1).
        $vector = $this->loadGoldenVector();
        self::assertSame(1129142785, $vector['advisoryLockPair']['classId']);
        self::assertSame(1, $vector['advisoryLockPair']['objId']);

        for ($i = 1; $i <= $iterations; $i++) {
            $item = $this->mugV1Item ?? throw new \LogicException;
            $location = $this->locationId ?? throw new \LogicException;
            $level = Inventory::stock()->level($item, $location);
            if ($level->available < 1) {
                Inventory::stock()->receive(new ReceiveStock($item, $location, 1 - $level->available));
            }

            // Use a fresh price list with higher priority for each iteration.
            $cart = $this->preparePhysicalPickupCart('p1');
            $offer = $this->quoteCart($cart);
            $newMinor = self::UNIT_PRICE_MINOR + ($i * 100);

            $barrierDir = $this->makeBarrierDir();
            try {
                $results = $this->runTwoWorkers($workerScript, [
                    [
                        'mode' => 'confirm',
                        'schema' => $this->schemaName,
                        'workerId' => 'C',
                        'barrierDir' => $barrierDir,
                        'cartId' => $cart->id->value,
                        'offerId' => $offer->offerId,
                        'cartVersion' => $cart->version,
                        'termsHash' => $offer->termsHash,
                        'totalMinor' => $offer->total->amountMinor,
                        'currency' => self::CURRENCY,
                        'idempotencyKey' => 'race-price-'.$i,
                        'scopeRef' => self::INSTALL_ID.'/'.self::SITE_ID,
                        'subjectRef' => $this->guestSubjectHash(),
                        'aliases' => [(string) $this->mugV1 => 'v1', (string) $this->mugV2 => 'v2'],
                    ],
                    [
                        'mode' => 'price',
                        'schema' => $this->schemaName,
                        'workerId' => 'P',
                        'barrierDir' => $barrierDir,
                        'priceListCode' => 'priority-'.$i,
                        'channelId' => $this->channelId()->value,
                        'sellable' => (string) $sellable,
                        'newPriceMinor' => $newMinor,
                        'currency' => self::CURRENCY,
                        'priority' => 100 + $i,
                    ],
                ]);
            } finally {
                $this->removeBarrierDir($barrierDir);
            }

            $confirm = $results[0]['workerId'] === 'C' ? $results[0] : $results[1];
            $price = $results[0]['workerId'] === 'P' ? $results[0] : $results[1];
            self::assertSame('ok', $price['outcome'], "Iteration {$i}: price worker failed: ".json_encode($price));

            // Either confirm won before exclusive lock (placed at quoted total), or lost after price commit (quote_changed).
            self::assertTrue(
                $confirm['status'] === 'placed' || $confirm['rejectionCode'] === 'quote_changed',
                "Iteration {$i}: unexpected confirm result: ".json_encode($confirm),
            );
            if ($confirm['status'] === 'placed') {
                $accepted = Sales::confirmedCheckout()->acceptedForOrder(new OrderId($confirm['orderId']));
                self::assertNotNull($accepted);
                self::assertSame($offer->total->amountMinor, $accepted->total->amountMinor);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return list<array<string, mixed>>
     */
    private function runTwoWorkers(string $script, array $specs): array
    {
        $barrierDir = (string) $specs[0]['barrierDir'];
        $processes = [];
        foreach ($specs as $spec) {
            $specFile = $barrierDir.'/spec.'.$spec['workerId'].'.json';
            file_put_contents($specFile, json_encode($spec, JSON_THROW_ON_ERROR));
            $proc = new Process([PHP_BINARY, $script, $specFile], dirname(__DIR__, 3), [
                'APP_ENV' => 'testing',
            ]);
            $proc->setTimeout(60);
            $proc->start();
            $processes[] = $proc;
        }

        $deadline = hrtime(true) + 15_000_000_000;
        while (true) {
            $readyA = is_file($barrierDir.'/ready.'.$specs[0]['workerId']);
            $readyB = is_file($barrierDir.'/ready.'.$specs[1]['workerId']);
            if ($readyA && $readyB) {
                break;
            }
            foreach ($processes as $idx => $proc) {
                $readyFile = $barrierDir.'/ready.'.$specs[$idx]['workerId'];
                if (! is_file($readyFile) && ! $proc->isRunning()) {
                    foreach ($processes as $other) {
                        $other->stop(1);
                    }
                    self::fail('Race worker exited before barrier: '.$proc->getErrorOutput().' / '.$proc->getOutput());
                }
            }
            if (hrtime(true) > $deadline) {
                foreach ($processes as $proc) {
                    $proc->stop(1);
                }
                self::fail('Timed out waiting for race workers at barrier.');
            }
            usleep(500);
        }

        file_put_contents($barrierDir.'/go', 'go');

        $out = [];
        foreach ($processes as $proc) {
            $proc->wait();
            self::assertSame(0, $proc->getExitCode(), 'Worker failed: '.$proc->getErrorOutput().' / '.$proc->getOutput());
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode(trim($proc->getOutput()), true, 16, JSON_THROW_ON_ERROR);
            $out[] = $decoded;
        }

        self::assertNotSame($out[0]['pgPid'], $out[1]['pgPid'], 'Race workers must use distinct PG backend PIDs.');

        return $out;
    }

    private function makeBarrierDir(): string
    {
        $dir = sys_get_temp_dir().'/flexstore-j08-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);

        return $dir;
    }

    private function removeBarrierDir(string $dir): void
    {
        $files = glob($dir.'/*');
        foreach ($files !== false ? $files : [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
