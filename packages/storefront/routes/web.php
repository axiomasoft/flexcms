<?php

declare(strict_types=1);

use FlexStore\Storefront\Http\Shop;
use FlexStore\Storefront\Http\StoreRequest;
use Illuminate\Support\Facades\Route;

Route::middleware([StoreRequest::class, 'web'])->group(function () {
    Route::get('shop', [Shop::class, 'offers']);
    Route::get(config('storefront.slug', 'shop/cup'), [Shop::class, 'offers']);
    Route::get('shop/{slug}', [Shop::class, 'productBySlug'])
        ->where('slug', '[a-z0-9][a-z0-9-]{0,127}');
    Shop::routes();
});
