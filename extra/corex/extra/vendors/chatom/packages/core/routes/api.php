<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Http\Controllers\ChannelController;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Documents\Internal\Http\Controllers\ExtensionActionController;
use Chatom\Mentions\Internal\Http\Controllers\MentionController;
use Chatom\Messages\Internal\Http\Controllers\MessageController;
use Chatom\Messages\Internal\Http\Controllers\RecoveryController;
use Chatom\Pins\Internal\Http\Controllers\PinController;
use Chatom\Reactions\Internal\Http\Controllers\ReactionController;
use Chatom\ReadState\Internal\Http\Controllers\ReadReceiptController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| chatom HTTP access layer
|--------------------------------------------------------------------------
| The REST surface over the chat domain. Every route runs the configured base
| middleware (chatom.route.middleware, default 'api') plus 'chatom.user', which
| resolves the acting Actor and 401s when it cannot. Controllers stay thin —
| reads go through services/repositories, writes through services, responses
| through Resources.
*/

$settings = app(RouteSettings::class);

Route::prefix($settings->prefix)
    ->middleware([...$settings->middleware, 'chatom.user'])
    ->name('chatom.')
    ->group(function (): void {
        // Channels
        Route::get('channels', [ChannelController::class, 'index'])->name('channels.index');
        Route::post('channels', [ChannelController::class, 'store'])->name('channels.store');
        Route::get('channels/{channel}', [ChannelController::class, 'show'])->name('channels.show');
        Route::patch('channels/{channel}', [ChannelController::class, 'update'])->name('channels.update');
        Route::delete('channels/{channel}', [ChannelController::class, 'destroy'])->name('channels.destroy');
        Route::post('channels/{channel}/archive', [ChannelController::class, 'archive'])->name('channels.archive');
        Route::post('channels/{channel}/unarchive', [ChannelController::class, 'unarchive'])->name('channels.unarchive');

        // Members
        Route::post('channels/{channel}/members', [ChannelController::class, 'storeMember'])->name('channels.members.store');
        Route::delete('channels/{channel}/members/{member}', [ChannelController::class, 'destroyMember'])->name('channels.members.destroy');

        // Messages
        Route::get('channels/{channel}/messages', [MessageController::class, 'index'])->name('messages.index');
        Route::get('channels/{channel}/recovery', [RecoveryController::class, 'show'])->name('channels.recovery');
        Route::post('channels/{channel}/messages', [MessageController::class, 'store'])->name('messages.store');
        Route::get('messages/{message}', [MessageController::class, 'show'])->name('messages.show');
        Route::patch('messages/{message}', [MessageController::class, 'update'])->name('messages.update');
        Route::delete('messages/{message}', [MessageController::class, 'destroy'])->name('messages.destroy');

        // Mentions (per-actor inbox)
        Route::get('mentions', [MentionController::class, 'index'])->name('mentions.index');

        // Reactions
        Route::post('messages/{message}/reactions', [ReactionController::class, 'store'])->name('reactions.store');
        Route::delete('messages/{message}/reactions', [ReactionController::class, 'destroy'])->name('reactions.destroy');

        // Interactive extension actions (server-authoritative round-trip)
        Route::post('messages/{message}/nodes/{instance}/actions', [ExtensionActionController::class, 'store'])->name('nodes.actions');
        Route::post('messages/{message}/nodes/{instance}/actions/replay', [ExtensionActionController::class, 'replay'])->name('nodes.actions.replay');

        // Pins
        Route::post('messages/{message}/pin', [PinController::class, 'store'])->name('pins.store');
        Route::delete('messages/{message}/pin', [PinController::class, 'destroy'])->name('pins.destroy');
        Route::get('channels/{channel}/pins', [PinController::class, 'index'])->name('channels.pins');

        // Read receipts (cursor model)
        Route::post('channels/{channel}/read', [ReadReceiptController::class, 'store'])->name('reads.store');
        Route::get('channels/{channel}/unread', [ReadReceiptController::class, 'unread'])->name('reads.unread');

    });
