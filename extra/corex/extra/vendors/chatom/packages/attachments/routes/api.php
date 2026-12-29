<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Http\Controllers\AttachmentController;
use Illuminate\Support\Facades\Route;

// Loaded by core inside its API route group (prefix, middleware and the `chatom.` name prefix).
Route::post('channels/{channel}/attachments', [AttachmentController::class, 'store'])->name('channels.attachments');
