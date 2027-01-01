<?php

declare(strict_types=1);

use Flex\Tenancy\Authentication\Internal\Http\Controllers\LogoutController;
use Flex\Tenancy\Authentication\Internal\Http\Controllers\OidcLoginController;
use Illuminate\Support\Facades\Route;

// The provider loads these routes when flex-tenancy.oidc.enabled is true.
// The OIDC handlers require an active tenant context.
Route::middleware('tenant')->group(function (): void {
    Route::get('/auth/login', [OidcLoginController::class, 'redirect'])
        ->name('flex.tenancy.oidc.login');

    Route::get('/auth/callback', [OidcLoginController::class, 'callback'])
        ->name('flex.tenancy.oidc.callback');

    Route::post('/auth/logout', [LogoutController::class, 'logout'])
        ->name('flex.tenancy.oidc.logout');
});
