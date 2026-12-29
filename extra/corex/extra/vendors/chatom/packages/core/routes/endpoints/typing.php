<?php

declare(strict_types=1);

use Chatom\Presence\Internal\Http\Controllers\TypingController;
use Illuminate\Support\Facades\Route;

Route::post('channels/{channel}/typing/start', [TypingController::class, 'start'])->name('typing.start');
Route::post('channels/{channel}/typing/stop', [TypingController::class, 'stop'])->name('typing.stop');
