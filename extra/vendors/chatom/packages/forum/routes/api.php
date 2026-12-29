<?php

declare(strict_types=1);

use Chatom\Forum\Moderation\Internal\Http\Controllers\ForumModerationController;
use Chatom\Forum\ReadState\Internal\Http\Controllers\ForumReadStateController;
use Chatom\Forum\Search\Internal\Http\Controllers\ForumSearchController;
use Chatom\Forum\Subscriptions\Internal\Http\Controllers\ForumSubscriptionController;
use Chatom\Forum\Taxonomy\Internal\Http\Controllers\ForumTaxonomyController;
use Chatom\Forum\Topics\Internal\Http\Controllers\ForumTopicController;
use Chatom\Forum\Votes\Internal\Http\Controllers\ForumVoteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| axiomasoft/chatom-forum HTTP access layer
|--------------------------------------------------------------------------
| The forum REST surface. Core loads this file for the forum plugin inside its
| own API route group — the same chatom.route.prefix and chatom.route.middleware
| plus the 'chatom.user' resolver and the `chatom.` name prefix — so a forum
| endpoint is indistinguishable from a core one to the client and shares the
| acting-Actor resolution. Names stay `chatom.forum.*`.
|
| Every write is a thin controller running a forum operation (ForumPlugin).
*/

Route::name('forum.')
    ->group(function (): void {
        Route::get('forum/categories', [ForumTaxonomyController::class, 'categories'])
            ->name('categories.index');

        Route::get('forum/tags', [ForumTaxonomyController::class, 'tags'])
            ->name('tags.index');

        Route::post('forum/topics', [ForumTopicController::class, 'store'])
            ->name('topics.store');

        Route::get('forum/topics', [ForumTopicController::class, 'index'])
            ->name('topics.index');

        // Forum search: full-text over posts (PostgreSQL FTS / portable LIKE) with
        // category / tag / author / solved facets, default recent sort cursor-paginated.
        Route::get('forum/search', [ForumSearchController::class, 'search'])
            ->name('search');

        Route::get('forum/topics/{slug}', [ForumTopicController::class, 'show'])
            ->name('topics.show');

        Route::post('forum/topics/{slug}/accept', [ForumTopicController::class, 'accept'])
            ->name('topics.accept');

        Route::post('forum/messages/{id}/vote', [ForumVoteController::class, 'store'])
            ->name('messages.vote');

        // Post-hoc moderation. FLAG is a member capability (any topic member may report a
        // post once); HIDE / RESTORE and the flag QUEUE / RESOLVE are moderator-only,
        // grant-gated on the topic channel's DeleteAnyMessage grant. The pre-publish
        // PIPELINE and trust bands are a DEFERRED 7b follow-up, not wired here.
        Route::post('forum/messages/{id}/flag', [ForumModerationController::class, 'flag'])
            ->name('messages.flag');

        Route::post('forum/messages/{id}/hide', [ForumModerationController::class, 'hide'])
            ->name('messages.hide');

        Route::post('forum/messages/{id}/restore', [ForumModerationController::class, 'restore'])
            ->name('messages.restore');

        Route::get('forum/topics/{slug}/flags', [ForumModerationController::class, 'queue'])
            ->name('topics.flags');

        Route::post('forum/flags/{id}/resolve', [ForumModerationController::class, 'resolve'])
            ->name('flags.resolve');

        // Read-tracking: advance the viewer's forward-only read watermark on a topic.
        Route::post('forum/topics/{slug}/read', [ForumReadStateController::class, 'store'])
            ->name('topics.read');

        // Subscriptions (watch levels): list / create / update / delete the viewer's
        // own subscriptions for topic|category|tag targets. POST and PUT both upsert
        // (create/switch level) via the unique (member, target) key.
        Route::get('forum/subscriptions', [ForumSubscriptionController::class, 'index'])
            ->name('subscriptions.index');

        Route::post('forum/subscriptions', [ForumSubscriptionController::class, 'store'])
            ->name('subscriptions.store');

        Route::put('forum/subscriptions', [ForumSubscriptionController::class, 'store'])
            ->name('subscriptions.update');

        Route::delete('forum/subscriptions', [ForumSubscriptionController::class, 'destroy'])
            ->name('subscriptions.destroy');
    });
