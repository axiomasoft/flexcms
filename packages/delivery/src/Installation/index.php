<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Sites\{ResolveSite, SiteInput};
use FlexCMS\Sites\Installation\VerifiedInstall;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$root = dirname(__DIR__);
$private = getenv('FLEXCMS_CLOSED_POOL', true);
if (PHP_SAPI !== 'fpm-fcgi' || !$private || realpath($_SERVER['DOCUMENT_ROOT']) !== __DIR__) {
    http_response_code(503);
    exit;
}
require_once $root.'/packages/delivery/src/Installation/load.php';
$host = json_decode(InstallIntent::file($private.'/host.json'), true, flags: JSON_THROW_ON_ERROR);
InstallFailure::check($host['tree'] === $root, 'wrong_tree');
if ($_SERVER['REQUEST_URI'] === '/_environment') {
    header('Content-Type: application/json');
    echo json_encode(ProbeInstall::environment($root));
    exit;
}
require_once $root.'/vendor/autoload.php';
$app = Host::application($private, $host, trim(InstallIntent::file(dirname($private).'/shared/secrets/app.key')));
$app->booted(static function () use ($host) {
    VerifiedInstall::closedProbe();
    Route::get('/', static function (Request $request) use ($host) {
        app(ResolveSite::class)->handle(SiteInput::http($request));
        return response('<!doctype html><html lang="ru"><head><title>FlexCMS</title></head><body><main><h1>FlexCMS</h1>'
            .($host['profile'] === 'store' ? '<a href="/shop">Магазин</a> ' : '')
            .'<a href="/admin/login">Войти</a></main></body></html>')->header('X-Release', $host['release']);
    });
    Route::get('/install', static function (Request $request) {
        app(ResolveSite::class)->handle(SiteInput::http($request));
        return response('<!doctype html><html lang="ru"><body><main>Установка закрыта</main></body></html>', 403);
    });
});
$app->handleRequest(Request::capture());
