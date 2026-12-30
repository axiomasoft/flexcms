<?php

declare(strict_types=1);

use FlexCMS\Panels\Http\Middleware\EnterPackmanPanel;
use FlexCMS\Panels\Http\Middleware\UsePanelSessionCookie;
use FlexCMS\Site\Http\TrustHostsMiddleware;
use FlexCMS\System\Release\WriteBarrierMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\ServiceProvider;

/** @var list<class-string<ServiceProvider>> $providers */
$providers = require __DIR__.'/providers.php';

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders($providers)
    ->withRouting()
    ->withMiddleware(static function (Middleware $middleware): void {
        $middleware->alias([
            EnterPackmanPanel::ALIAS => EnterPackmanPanel::class,
            'flexcms.trust-hosts' => TrustHostsMiddleware::class,
            'flexcms.write-barrier' => WriteBarrierMiddleware::class,
            'flexcms.panel-cookie' => UsePanelSessionCookie::class,
        ]);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {})
    ->create();
