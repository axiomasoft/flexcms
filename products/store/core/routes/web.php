<?php

declare(strict_types=1);

use FlexStore\Core\Http\Shop;
use FlexStore\Core\Http\StoreRequest;
use Illuminate\Support\Facades\Route;

Route::middleware([StoreRequest::class, 'web'])->group(function () {
    Route::get('shop', [Shop::class, 'offers']);
    Route::get(config('store.slug', 'shop/cup'), [Shop::class, 'offers']);
    Route::get('shop/{slug}', [Shop::class, 'productBySlug'])
        ->where('slug', '[a-z0-9][a-z0-9-]{0,127}');
    Shop::routes();
});
