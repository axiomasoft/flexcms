<?php

declare(strict_types=1);

use FlexStore\Core\Http\Shop;
use FlexStore\Core\Http\StoreRequest;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware([StoreRequest::class, 'web'])->group(function () {
    Route::get('offers', [Shop::class, 'offers']);
    Shop::routes();
});
