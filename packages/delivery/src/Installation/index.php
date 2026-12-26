<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$root = dirname(__DIR__);
$private = getenv('FLEXCMS_CLOSED_POOL', true);
$docRoot = \Illuminate\Support\Facades\Request::server('DOCUMENT_ROOT');
if (PHP_SAPI !== 'fpm-fcgi' || ! is_string($private) || $private === '' || ! is_string($docRoot) || realpath($docRoot) !== __DIR__) {
    http_response_code(503);
    exit;
}
require_once $root.'/bootstrap/local-autoload.php';
$host = json_decode(InstallIntent::file($private.'/host.json'), true, flags: JSON_THROW_ON_ERROR);
InstallFailure::check($host['tree'] === $root, 'wrong_tree');
if (\Illuminate\Support\Facades\Request::server('REQUEST_URI') === '/_deployment') {
    // Only a dedicated pool can supply the startup pin. FastCGI request parameters cannot set it.
    $pin = getenv('FLEXCMS_POOL_PLAN', true);
    $planHash = hash_file('sha256', $root.'/bootstrap/plan.json');
    if (! is_string($pin) || $pin === '' || ! is_string($planHash) || (\Illuminate\Support\Facades\Request::server('FLEXCMS_LOCAL_PROBE') ?? null) !== '1' || \Illuminate\Support\Facades\Request::server('REMOTE_ADDR') !== '127.0.0.1'
        || \Illuminate\Support\Facades\Request::server('REQUEST_METHOD') !== 'GET' || \Illuminate\Support\Facades\Request::server('HTTP_HOST') !== $host['domain']
        || ! hash_equals($host['plan'], $pin) || ! hash_equals($pin, $planHash)) {
        http_response_code(404);
        exit;
    }
    $barrier = new WriteBarrier;
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['pid' => getmypid(), 'php' => PHP_VERSION_ID, 'plan' => $pin,
        'barrier' => getenv(WriteBarrier::ENV_BARRIER_FILE, true) === dirname($private).'/shared/write-barrier.json'
            ? (int) $barrier->isWriteBlocked() : -1]);
    exit;
}
if (\Illuminate\Support\Facades\Request::server('REQUEST_URI') === '/_environment') {
    header('Content-Type: application/json');
    echo json_encode(ProbeInstall::environment($root));
    exit;
}
require_once $root.'/vendor/autoload.php';
$app = Host::application($private, $host, trim(InstallIntent::file(dirname($private).'/shared/secrets/app.key')));
$app->booted(static function () use ($host): void {
    $marker = DB::table('dlv_installations')->sole();
    if ($marker->stage === 'installing') {
        VerifiedInstall::closedProbe();
    } else {
        InstallFailure::check($marker->stage === 'ready' && $marker->active_release === $host['release'], 'foreign_marker');
    }
    app('events')->listen(RequestHandled::class, static function (RequestHandled $event) use ($host): void {
        if ($event->request->path() === '/' && $event->response->isOk()) {
            $event->response->headers->set('X-Release', $host['release']);
        }
    });
    Route::get('/install', static function (Request $request): ResponseFactory|Response {
        app(ResolveSite::class)->handle(SiteInput::http($request));

        return response('<!doctype html><html lang="ru"><body><main>Установка закрыта</main></body></html>', 403);
    });
});
$app->handleRequest(Request::capture());
