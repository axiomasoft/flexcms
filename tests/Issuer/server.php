<?php

declare(strict_types=1);

// Standalone HTTP server entrypoint for the isolated Test Issuer (php -S 127.0.0.1:<port> tests/Issuer/server.php)
// Zero Laravel / vendor dependencies.

$repoRoot = dirname(__DIR__, 2);
if (! class_exists(CanonicalJson::class)) {
    require_once $repoRoot.'/tools/release/LocalAutoload.php';
    LocalAutoload::register($repoRoot);
}
require_once $repoRoot.'/tests/Support/Publisher/PublisherKeyring.php';
require_once $repoRoot.'/tests/Support/Publisher/PublisherStore.php';
require_once $repoRoot.'/tests/Support/Publisher/ActivationEndpoint.php';
require_once $repoRoot.'/tests/Support/Publisher/DeliveryEndpoint.php';
require_once $repoRoot.'/tests/Issuer/Router.php';

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Release\LocalAutoload;
use Tests\Issuer\Router;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\PublisherStore;

$keyringFile = (string) getenv('T05_ISSUER_KEYRING_FILE');
$pgHost = (string) (getenv('T05_ISSUER_PG_HOST') ?: '127.0.0.1');
$pgPort = (int) (getenv('T05_ISSUER_PG_PORT') ?: 5432);
$pgDb = (string) (getenv('T05_ISSUER_PG_DB') ?: 't05_issuer');
$pgUser = (string) (getenv('T05_ISSUER_PG_USER') ?: 'postgres');
$pgPass = (string) (getenv('T05_ISSUER_PG_PASS') ?: 'postgres');
$ttl = (int) (getenv('T05_ISSUER_DELIVERY_TTL') ?: 600);

$keyring = PublisherKeyring::loadFromFile($keyringFile);
$store = PublisherStore::connectPgsql($pgHost, $pgPort, $pgDb, $pgUser, $pgPass);
$router = new Router($store, $keyring, $ttl);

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

$response = $router->dispatch($method, $uri, $headers, $rawBody);

if (! empty($response['dropAfterCommit'])) {
    // Deliberately send malformed/truncated HTTP by exiting with 0 bytes after committing in PG!
    // Sending Content-Length: 99999 with empty body forces cURL CURLE_PARTIAL_FILE (errno 18) -> network_response_lost!
    http_response_code(200);
    header('Content-Type: application/json');
    header('Content-Length: 99999');
    flush();
    exit(0);
}

http_response_code($response['status']);
header('Content-Type: '.$response['contentType']);
header('Content-Length: '.strlen($response['rawBody']));
echo $response['rawBody'];
