<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Persistence;

use Chatom\Forum\Taxonomy\Internal\Models\ForumTopicTag;
use Packman\Attributes\Internal;

/**
 * Write side of the applied-tags pivot (chatom_forum_topic_tags). Replaces a topic's
 * tag set idempotently: clears the current rows and inserts the requested ones. Opens
 * no transactions and dispatches no events — it runs inside the operation's transaction
 * and its Persist stage owns the lifecycle.
 *
 * Applying a tag NEVER changes the topic's visibility; whether a restricted tag MAY
 * be applied is decided upstream (the ManageTags grant), not here.
 */
#[Internal]
final readonly class ForumTopicTagStoreRepository
{
    /**
     * Replace the tag set of a topic (by channel id) with exactly $tagIds. Idempotent:
     * the prior rows are dropped and the new set inserted, so re-applying the same set
     * is a no-op in effect.
     *
     * @param  array<int, string>  $tagIds
     */
    public function sync(string $channelId, array $tagIds): void
    {
        ForumTopicTag::query()->forTopic($channelId)->delete();

        foreach (array_unique($tagIds) as $tagId) {
            ForumTopicTag::query()->create([
                'channel_id' => $channelId,
                'tag_id' => $tagId,
            ]);
        }
    }
}
