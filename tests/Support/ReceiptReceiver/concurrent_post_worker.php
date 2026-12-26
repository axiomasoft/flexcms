<?php

declare(strict_types=1);

// Concurrency worker for 2-process receiver POST race proof (06-receiver.md):
// Two separate OS processes with independent PG connections race on Inbox::accept() for the same (source, eventId).

$repoRoot = dirname(__DIR__, 3);
if (! class_exists(CanonicalJson::class)) {
    require_once $repoRoot.'/tools/release/LocalAutoload.php';
    LocalAutoload::register($repoRoot);
}
if (! class_exists(Inbox::class)) {
    foreach (['VerifiedEvent', 'ReceiverReceipt', 'ReceiverConflictException', 'Inbox', 'Signer', 'EventEndpoint', 'ReceiptEndpoint', 'ReceiverRouter'] as $receiverClass) {
        require_once __DIR__.'/'.$receiverClass.'.php';
    }
}

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Release\LocalAutoload;
use Tests\Support\ReceiptReceiver\Inbox;
use Tests\Support\ReceiptReceiver\VerifiedEvent;

$payload = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);

$inbox = Inbox::connectPgsql(
    (string) $payload['pgHost'],
    (int) $payload['pgPort'],
    (string) $payload['pgDb'],
    (string) $payload['pgUser'],
    (string) $payload['pgPass'],
);

$event = new VerifiedEvent(
    source: (string) $payload['source'],
    eventId: (string) $payload['eventId'],
    type: 'sales.order_placed',
    version: 1,
    testMode: true,
    scopeRef: (string) $payload['scopeRef'],
    orderId: (string) $payload['orderId'],
    rawBody: (string) $payload['rawBody'],
    eventSha256: (string) $payload['eventSha256'],
    deliveryId: (string) $payload['deliveryId'],
    attemptId: (string) $payload['attemptId'],
);

$readyFile = (string) $payload['readyFile'];
$goFile = (string) $payload['goFile'];
$holdBeforeEffectMs = (int) ($payload['holdBeforeEffectMs'] ?? 0);

file_put_contents($readyFile, (string) getmypid());
$deadline = microtime(true) + 10.0;
while (! is_file($goFile) && microtime(true) < $deadline) {
    usleep(5000);
}

$t0 = microtime(true);
$receipt = $inbox->accept(
    $event,
    $holdBeforeEffectMs > 0
        ? static function () use ($holdBeforeEffectMs): void {
            usleep($holdBeforeEffectMs * 1000);
        }
    : null,
);
$t1 = microtime(true);

echo json_encode([
    'pid' => getmypid(),
    'receiptId' => $receipt->receiptId,
    'created' => $receipt->created,
    'eventSha256' => $receipt->eventSha256,
    'startedAtMs' => (int) round($t0 * 1000),
    'finishedAtMs' => (int) round($t1 * 1000),
], JSON_THROW_ON_ERROR);
