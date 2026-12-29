<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Http\Resources;

use Packman\Attributes\Internal;

/**
 * Builds the accepted-answer flag exposed on a post resource — { is_accepted } — so the
 * client can highlight the post the topic marked as its answer. It rides on the
 * MessageResource's space-extras hook (withSpaceExtras), landing under the resource's
 * `extra.is_accepted`, the same way ForumPostVote adds the vote aggregate WITHOUT
 * editing core's MessageResource.
 *
 * Pure shaping (no queries): the topic's single accepted_message_id is already loaded
 * on the topic the controller resolved, so the flag is a plain per-post comparison
 * against it — no extra query, batched across the page.
 */
#[Internal]
final class ForumPostAccepted
{
    /**
     * The space-extras block for one post: { is_accepted } — true only for the single
     * post whose id equals the topic's accepted_message_id, false for every other post
     * (and for every post when the topic has no accepted answer yet).
     *
     * @return array<string, mixed>
     */
    public static function extra(string $messageId, ?string $acceptedMessageId): array
    {
        return [
            'is_accepted' => $acceptedMessageId !== null && $messageId === $acceptedMessageId,
        ];
    }
}
