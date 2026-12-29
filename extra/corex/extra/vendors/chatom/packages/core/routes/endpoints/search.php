<?php

declare(strict_types=1);

use Chatom\Search\Internal\Http\Controllers\SearchController;
use Illuminate\Support\Facades\Route;

Route::get('channels/{channel}/search', [SearchController::class, 'index'])->name('channels.search');
