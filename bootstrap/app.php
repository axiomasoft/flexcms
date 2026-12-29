<?php

declare(strict_types=1);

use FlexCMS\Content\Console\SiteExportCommand;
use FlexCMS\Content\Console\SiteImportCommand;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\ServiceProvider;

/** @var list<class-string<ServiceProvider>> $providers */
$providers = require __DIR__.'/providers.php';

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders($providers)
    ->withCommands([SiteExportCommand::class, SiteImportCommand::class])
    ->withRouting()
    ->withMiddleware(static function (Middleware $middleware): void {})
    ->withExceptions(static function (Exceptions $exceptions): void {})
    ->create();
