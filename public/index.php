<?php

declare(strict_types=1);

use Flex\Setup\Host;
use Flex\Setup\ProbeInstall;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
if (is_file($root.'/bootstrap/local-autoload.php')) {
    require_once $root.'/bootstrap/local-autoload.php';
}

$closedPool = getenv('FLEXCMS_CLOSED_POOL');
if (class_exists(ProbeInstall::class) && is_string($closedPool) && $closedPool !== '') {
    $uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($uri === '/_environment') {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(ProbeInstall::environment($root), JSON_THROW_ON_ERROR);
        exit(0);
    }
}

if (class_exists(Host::class)) {
    $privateDir = Host::discoverPrivateDir($root);
    if ($privateDir !== null) {
        $app = Host::fromPrivateDir($privateDir);
        $app->handleRequest(Request::capture());
        exit(0);
    }
}

/** @var Application $app */
$app = require_once $root.'/bootstrap/app.php';
$app->handleRequest(Request::capture());
