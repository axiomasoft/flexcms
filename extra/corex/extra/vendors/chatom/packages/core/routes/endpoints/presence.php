<?php

declare(strict_types=1);

use Chatom\Presence\Internal\Http\Controllers\PresenceController;
use Illuminate\Support\Facades\Route;

Route::post('presence/heartbeat', [PresenceController::class, 'heartbeat'])->name('presence.heartbeat');
Route::get('channels/{channel}/online', [PresenceController::class, 'online'])->name('presence.online');
