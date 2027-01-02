<?php

declare(strict_types=1);

use Flex\Panels\Http\Middleware\EnterPackmanPanel;
use Flex\Panels\Http\Middleware\UsePanelSessionCookie;
use Flex\Site\Http\TrustHostsMiddleware;
use Flex\System\Release\WriteBarrierMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\ServiceProvider;

if (is_file(__DIR__.'/local-autoload.php')) {
    require_once __DIR__.'/local-autoload.php';
}

/** @var list<class-string<ServiceProvider>> $providers */
$providers = require __DIR__.'/providers.php';

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders($providers, withBootstrapProviders: false)
    ->withRouting()
    ->withMiddleware(static function (Middleware $middleware): void {
        $middleware->prependToPriorityList(StartSession::class, UsePanelSessionCookie::class);
        $middleware->alias([
            EnterPackmanPanel::ALIAS => EnterPackmanPanel::class,
            ...class_exists(TrustHostsMiddleware::class) ? ['flexcms.trust-hosts' => TrustHostsMiddleware::class] : [],
            ...class_exists(WriteBarrierMiddleware::class) ? ['flexcms.write-barrier' => WriteBarrierMiddleware::class] : [],
            'flexcms.panel-cookie' => UsePanelSessionCookie::class,
        ]);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {})
    ->create();
