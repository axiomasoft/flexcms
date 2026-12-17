<?php

declare(strict_types=1);

use Commerz\Errors\CommerzException;
use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Tests\Acceptance\P6\ShopFixture;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ShopFixture.php';

/**
 * Independent worker CLI process for P6 2-process PostgreSQL concurrency probes.
 * Args: <workerId> <barrierDir> <cartId> <totalMinor> <currency> <idempotencyKey>
 */
if ($argc < 7) {
    fwrite(STDERR, "Usage: worker.php <workerId> <barrierDir> <cartId> <totalMinor> <currency> <idempotencyKey>\n");
    exit(2);
}

[, $workerId, $barrierDir, $cartId, $totalMinorRaw, $currency, $idempotencyKey] = $argv;
$totalMinor = (int) $totalMinorRaw;

ShopFixture::bootApplication();

$pidRow = DB::selectOne('select pg_backend_pid() as pid');
$pgPid = is_object($pidRow) ? (int) $pidRow->pid : 0;

$readyFile = $barrierDir . '/ready.' . $workerId;
$tmpReadyFile = $readyFile . '.tmp';
$goFile = $barrierDir . '/go';
file_put_contents($tmpReadyFile, json_encode(['workerId' => $workerId, 'pgPid' => $pgPid], JSON_THROW_ON_ERROR));
rename($tmpReadyFile, $readyFile);

$deadline = hrtime(true) + 15_000_000_000;
while (! is_file($goFile)) {
    if (hrtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout waiting for {$goFile}\n");
        exit(3);
    }
    usleep(500);
}

$startedAtNs = hrtime(true);
$outcome = 'ok';
$orderId = null;
$exceptionClass = null;
$exceptionCode = null;
$exceptionMessage = null;

try {
    $order = Sales::checkout()->place(new PlaceOrder(
        new CartId($cartId),
        Money::ofMinor($totalMinor, $currency),
        IdempotencyKey::of($idempotencyKey),
    ));
    $orderId = $order->id->value;
} catch (Throwable $e) {
    $outcome = 'error';
    $exceptionClass = $e::class;
    $exceptionCode = $e instanceof CommerzException ? $e->code() : null;
    $exceptionMessage = $e->getMessage();
}

$finishedAtNs = hrtime(true);

echo json_encode([
    'workerId' => $workerId,
    'pgPid' => $pgPid,
    'cartId' => $cartId,
    'idempotencyKey' => $idempotencyKey,
    'outcome' => $outcome,
    'orderId' => $orderId,
    'exceptionClass' => $exceptionClass,
    'exceptionCode' => $exceptionCode,
    'exceptionMessage' => $exceptionMessage,
    'startedAtNs' => $startedAtNs,
    'finishedAtNs' => $finishedAtNs,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
