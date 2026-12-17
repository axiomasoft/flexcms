<?php

declare(strict_types=1);

use Commerz\Errors\CommerzException;
use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Tests\Acceptance\P6\ShopFixture;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ShopFixture.php';

/**
 * Independent worker CLI process for T14 2-process ConfirmedCheckout::confirm() races.
 * Reads JSON payload from stdin, signals barrier readiness atomically via rename(), waits for `go`,
 * executes ConfirmedCheckout::confirm(), and writes JSON outcome to stdout.
 */
$raw = stream_get_contents(STDIN);
if (! is_string($raw) || trim($raw) === '') {
    fwrite(STDERR, "Expected JSON payload on stdin.\n");
    exit(2);
}

/** @var array{
 *   workerId: string,
 *   barrierDir: string,
 *   cartId: string,
 *   offerId: string,
 *   cartVersion: int,
 *   termsHash: string,
 *   totalMinor: int,
 *   currency: string,
 *   idempotencyKey: string,
 *   scopeRef: string,
 *   subjectRef: string,
 *   testMode?: bool,
 *   sellerRef?: ?string,
 *   aliases?: array<string, string>
 * } $spec
 */
$spec = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);

ShopFixture::bootApplication();

$pidRow = DB::selectOne('select pg_backend_pid() as pid');
$pgPid = is_object($pidRow) ? (int) $pidRow->pid : 0;

$readyFile = $spec['barrierDir'] . '/ready.' . $spec['workerId'];
$tmpReadyFile = $readyFile . '.tmp';
$goFile = $spec['barrierDir'] . '/go';
file_put_contents($tmpReadyFile, json_encode(['workerId' => $spec['workerId'], 'pgPid' => $pgPid], JSON_THROW_ON_ERROR));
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
$status = null;
$orderId = null;
$eventId = null;
$cartVersion = null;
$convertedCartVersion = null;
$rejectionCode = null;
$replayed = null;
$exceptionClass = null;
$exceptionCode = null;
$exceptionMessage = null;

try {
    $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: new CartId($spec['cartId']),
        offerId: $spec['offerId'],
        cartVersion: $spec['cartVersion'],
        termsHash: $spec['termsHash'],
        expectedTotal: Money::ofMinor($spec['totalMinor'], $spec['currency']),
        idempotencyKey: IdempotencyKey::of($spec['idempotencyKey']),
        scopeRef: $spec['scopeRef'],
        subjectRef: $spec['subjectRef'],
        testMode: (bool) ($spec['testMode'] ?? true),
        aliases: $spec['aliases'] ?? [],
        sellerRef: $spec['sellerRef'] ?? null,
    ));

    $status = $receipt->status;
    $orderId = $receipt->orderId?->value;
    $eventId = $receipt->eventId;
    $cartVersion = $receipt->cartVersion;
    $convertedCartVersion = $receipt->convertedCartVersion;
    $rejectionCode = $receipt->rejectionCode;
    $replayed = $receipt->replayed;
} catch (Throwable $e) {
    $outcome = 'error';
    $exceptionClass = $e::class;
    $exceptionCode = $e instanceof CommerzException ? $e->code() : null;
    $exceptionMessage = $e->getMessage();
}

$finishedAtNs = hrtime(true);

echo json_encode([
    'workerId' => $spec['workerId'],
    'pgPid' => $pgPid,
    'cartId' => $spec['cartId'],
    'idempotencyKey' => $spec['idempotencyKey'],
    'outcome' => $outcome,
    'status' => $status,
    'orderId' => $orderId,
    'eventId' => $eventId,
    'cartVersion' => $cartVersion,
    'convertedCartVersion' => $convertedCartVersion,
    'rejectionCode' => $rejectionCode,
    'replayed' => $replayed,
    'exceptionClass' => $exceptionClass,
    'exceptionCode' => $exceptionCode,
    'exceptionMessage' => $exceptionMessage,
    'startedAtNs' => $startedAtNs,
    'finishedAtNs' => $finishedAtNs,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
