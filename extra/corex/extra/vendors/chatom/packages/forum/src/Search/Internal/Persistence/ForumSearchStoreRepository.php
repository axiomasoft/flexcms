<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use DateTimeInterface;
use Packman\Attributes\Internal;

/**
 * Write side of the forum search projection: the race-safe per-post upsert and the
 * delete. Opens no transactions and dispatches no events. ProjectSearchDocument
 * writes synchronously on the owning space connection; a failed projection rolls
 * back the domain write. The repair entry owns its separate space transaction.
 *
 * The projection is REBUILT, never incrementally patched: each upsert writes the full
 * denormalised row from the post, keyed on the unique message_id, so a duplicate event
 * (re-delivery) is idempotent and the document cannot drift from its post.
 */
#[Internal]
final readonly class ForumSearchStoreRepository
{
    /**
     * Upsert the search document for a post from its already-derived fields. An UPSERT
     * keyed on message_id is idempotent: a re-sent MessageSent or a MessageEdited for
     * the same post updates the same row instead of inserting a duplicate.
     *
     * body_text/category_id are refreshed on every write so an edit re-projects the
     * current values; channel_id/author_id/created_at are stable for a given post but
     * re-supplied so a first insert has them. The accepted/"solved" state is NOT stored
     * here — it is derived at query time from a topic join, so an accept needs no
     * re-projection.
     */
    public function upsert(
        string $messageId,
        string $channelId,
        ?string $categoryId,
        ActorRef $authorId,
        string $bodyText,
        ?DateTimeInterface $createdAt,
    ): void {
        ForumSearchDocument::query()->upsert(
            values: [
                [
                    'message_id' => $messageId,
                    'channel_id' => $channelId,
                    'category_id' => $categoryId,
                    'author_type' => $authorId->type, 'author_id' => $authorId->id,
                    'body_text' => $bodyText,
                    'created_at' => $createdAt,
                ],
            ],
            uniqueBy: ['message_id'],
            update: ['channel_id', 'category_id', 'author_type', 'author_id', 'body_text', 'created_at'],
        );
    }

    /**
     * Remove the search document for a post. Idempotent: deleting an absent document
     * (a post that was never a forum doc, or a double delete) is a no-op.
     */
    public function delete(string $messageId): void
    {
        ForumSearchDocument::query()->whereKey($messageId)->delete();
    }
}
