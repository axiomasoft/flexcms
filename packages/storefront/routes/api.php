<?php

declare(strict_types=1);

use FlexStore\Storefront\Http\Shop;
use FlexStore\Storefront\Http\StoreRequest;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware([StoreRequest::class, 'web'])->group(function () {
    Route::get('offers', [Shop::class, 'offers']);
    Shop::routes();
});
