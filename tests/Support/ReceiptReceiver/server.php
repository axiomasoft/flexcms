<?php

declare(strict_types=1);

// Standalone HTTP server entrypoint for the isolated Test Receipt Receiver:
//   php -S 127.0.0.1:<port> tests/Support/ReceiptReceiver/server.php
// Zero Laravel, zero Store DB access, zero outbound calls to Store.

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
use Tests\Support\ReceiptReceiver\ReceiverRouter;
use Tests\Support\ReceiptReceiver\Signer;

$pgHost = (string) (getenv('T16_RECEIVER_PG_HOST') ?: '127.0.0.1');
$pgPort = (int) (getenv('T16_RECEIVER_PG_PORT') ?: 5432);
$pgDb = (string) (getenv('T16_RECEIVER_PG_DB') ?: 't02_receiver');
$pgUser = (string) (getenv('T16_RECEIVER_PG_USER') ?: 'postgres');
$pgPass = (string) (getenv('T16_RECEIVER_PG_PASS') ?: 'postgres');
$keyId = (string) (getenv('T16_RECEIVER_KEY_ID') ?: 'test-store-s1-v1');
$source = (string) (getenv('T16_RECEIVER_SOURCE') ?: 'i1/s1/retail');
$scopeRef = (string) (getenv('T16_RECEIVER_SCOPE_REF') ?: 's1');
$sendSecret = (string) getenv('T16_RECEIVER_SEND_SECRET');
$replySecret = (string) getenv('T16_RECEIVER_REPLY_SECRET');
$faultFile = (string) getenv('T16_RECEIVER_FAULT_FILE');

$faults = [];
if ($faultFile !== '' && is_file($faultFile)) {
    $decoded = json_decode((string) file_get_contents($faultFile), true);
    if (is_array($decoded)) {
        $faults = $decoded;
    }
}

$nowTimestamp = is_int($faults['fixedNow'] ?? null) ? $faults['fixedNow'] : time();

$inbox = Inbox::connectPgsql($pgHost, $pgPort, $pgDb, $pgUser, $pgPass);
$signer = new Signer([
    $keyId => [
        'source' => $source,
        'sendSecret' => $sendSecret,
        'replySecret' => $replySecret,
        'testMode' => true,
    ],
]);
$router = new ReceiverRouter($inbox, $signer, $source, $scopeRef);

$headers = [];
foreach ($_SERVER as $key => $val) {
    if (str_starts_with($key, 'HTTP_') && is_string($val)) {
        $name = strtolower(str_replace('_', '-', substr($key, 5)));
        $headers[$name] = $val;
    }
}
if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
}

$rawBody = (string) file_get_contents('php://input');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');

$response = $router->dispatch($method, $uri, $headers, $rawBody, $nowTimestamp, $faults);

if (! empty($response['dropAfterCommit'])) {
    // Deliberately drop response AFTER receiver PostgreSQL commit:
    // Content-Length: 99999 with 0 bytes triggers cURL CURLE_PARTIAL_FILE (real network drop).
    http_response_code(200);
    header('Content-Type: application/json');
    header('Content-Length: 99999');
    flush();
    exit(0);
}

http_response_code($response['status']);
header('Content-Type: '.$response['contentType']);
foreach ($response['headers'] as $name => $val) {
    header($name.': '.$val);
}
header('Content-Length: '.strlen($response['rawBody']));
echo $response['rawBody'];
