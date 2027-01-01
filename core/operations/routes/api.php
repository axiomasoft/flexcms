<?php

declare(strict_types=1);

use Flex\Operations\Internal\Http\ApiController;
use Flex\Operations\Internal\Http\DiscoveryController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DiscoveryController::class, 'root'])->name('flex.api.discovery');
Route::get('v2/capabilities', [DiscoveryController::class, 'capabilities'])->name('flex.api.capabilities');
Route::get('v2/openapi.json', [DiscoveryController::class, 'openapi'])->name('flex.api.openapi');
Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'v2/{path?}', ApiController::class)
    ->where('path', '.*')
    ->fallback()
    ->name('flex.api.operation');
