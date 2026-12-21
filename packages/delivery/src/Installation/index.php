<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Sites\{ResolveSite, SiteInput};
use FlexCMS\Sites\Installation\VerifiedInstall;
use Illuminate\Foundation\Http\Events\RequestHandled;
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
if ($_SERVER['REQUEST_URI'] === '/_deployment') {
    // Only a dedicated pool can supply the startup pin. FastCGI request parameters cannot set it.
    $pin = getenv('FLEXCMS_POOL_PLAN', true);
    if (!$pin || ($_SERVER['FLEXCMS_LOCAL_PROBE'] ?? null) !== '1' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1'
        || $_SERVER['REQUEST_METHOD'] !== 'GET' || $_SERVER['HTTP_HOST'] !== $host['domain']
        || !hash_equals($host['plan'], $pin) || !hash_equals($pin, hash_file('sha256', $root.'/bootstrap/plan.json'))) {
        http_response_code(404);
        exit;
    }
    require_once $root.'/packages/delivery/src/Release/autoload.php';
    $barrier = new \FlexCMS\Delivery\Release\WriteBarrier();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['pid'=>getmypid(), 'php'=>PHP_VERSION_ID, 'plan'=>$pin,
        'barrier'=>getenv($barrier::ENV_BARRIER_FILE, true) === dirname($private).'/shared/write-barrier.json'
            ? (int)$barrier->isWriteBlocked() : -1]);
    exit;
}
if ($_SERVER['REQUEST_URI'] === '/_environment') {
    header('Content-Type: application/json');
    echo json_encode(ProbeInstall::environment($root));
    exit;
}
require_once $root.'/vendor/autoload.php';
$app = Host::application($private, $host, trim(InstallIntent::file(dirname($private).'/shared/secrets/app.key')));
$app->booted(static function () use ($host) {
    $marker = \Illuminate\Support\Facades\DB::table('dlv_installations')->sole();
    if ($marker->stage === 'installing') {
        VerifiedInstall::closedProbe();
    } else {
        InstallFailure::check($marker->stage === 'ready' && $marker->active_release === $host['release'], 'foreign_marker');
    }
    app('events')->listen(RequestHandled::class, static function (RequestHandled $event) use ($host) {
        if ($event->request->path() === '/' && $event->response->isOk()) {
            $event->response->headers->set('X-Release', $host['release']);
        }
    });
    Route::get('/install', static function (Request $request) {
        app(ResolveSite::class)->handle(SiteInput::http($request));
        return response('<!doctype html><html lang="ru"><body><main>Установка закрыта</main></body></html>', 403);
    });
});
$app->handleRequest(Request::capture());
