<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Support\Facades\Date;
use Packman\Attributes\Internal;

/**
 * Write side of the forum topic store. Persists the topic row and applies partial
 * updates (e.g. stamping first_message_id after the first post is sent, or the
 * accepted-answer pointer). Opens no transactions and dispatches no events — it runs
 * inside the operation's transaction and its Persist stage owns the lifecycle.
 */
#[Internal]
final readonly class ForumTopicStoreRepository
{
    /**
     * The topic row locked for the write, as committed now (the topic is keyed by its channel).
     */
    public function lockTopic(ForumTopic $topic): ForumTopic
    {
        return ForumTopic::query()->whereKey($topic->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Persist a new topic row from a plain attribute map.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): ForumTopic
    {
        $topic = new ForumTopic;
        $topic->fill($attributes);
        $topic->save();

        // Database defaults (counters and ranking state) are part of the creation response.
        return $topic->refresh();
    }

    /**
     * Apply a partial update to an existing topic row.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(ForumTopic $topic, array $attributes): ForumTopic
    {
        $topic->fill($attributes);
        $topic->save();

        return $topic;
    }

    /**
     * Move the topic's single accepted-answer pointer to $messageId, stamping who
     * accepted it and when, and flagging the topic for re-rank. Re-stamping the
     * already-accepted message is a no-op switch (the pointer is single); switching to a
     * different message replaces the old pointer atomically. Runs inside the operation's
     * transaction.
     */
    public function acceptAnswer(ForumTopic $topic, string $messageId, ActorRef $acceptorId): ForumTopic
    {
        return $this->update($topic, [
            'accepted_message_id' => $messageId,
            'accepted_at' => Date::now(),
            'accepted_by_member_type' => $acceptorId->type, 'accepted_by_member_id' => $acceptorId->id,
            'needs_rerank' => true,
        ]);
    }
}
