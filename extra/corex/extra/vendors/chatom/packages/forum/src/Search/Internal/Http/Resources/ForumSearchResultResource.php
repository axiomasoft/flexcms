<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Http\Resources;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Search\Internal\Services\ForumSearchReads;
use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

/**
 * One forum search hit: the post ref (message + channel), the topic-context facets
 * (category, accepted) and a plain-text snippet of the match. Read-only shaping of an
 * already-loaded ForumSearchDocument — no queries, no authorization (visibility is
 * enforced by the read repository before a row reaches here).
 *
 * The is_accepted badge is NOT a stored column: it is computed by comparing this post's
 * message_id to topic_accepted_message_id — the topic's CURRENT accepted-answer pointer,
 * exposed as a SELECT alias by the read repository's LEFT JOIN to chatom_forum_topics. So
 * the badge always reflects the current accepted answer with no accept-time re-projection
 * (and flips to the new post when the accepted answer is switched).
 *
 * @property ForumSearchDocument $resource
 */
#[Internal]
final class ForumSearchResultResource extends JsonResource
{
    use CollectsCursorPages;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'message_id' => (string) $this->resource->message_id,
            'channel_id' => (string) $this->resource->channel_id,
            'category_id' => $this->resource->category_id !== null
                ? (string) $this->resource->category_id
                : null,
            'author' => ['type' => $this->resource->author_type, 'id' => StoredValue::string($this->resource->author_id)],
            'is_accepted' => $this->isAccepted(),
            'snippet' => $this->snippet(),
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }

    /**
     * Whether this post is its topic's CURRENT accepted answer — computed, not stored: it
     * compares this row's message_id to topic_accepted_message_id (the topic's live
     * accepted-answer pointer, exposed as a SELECT alias by the read repository's LEFT JOIN
     * to chatom_forum_topics). A LEFT-joined doc whose channel has no topic (or no accepted
     * answer) has a null pointer → false. Because it reads the current pointer, it never
     * goes stale after an accept and flips when the accepted answer is switched.
     */
    private function isAccepted(): bool
    {
        $accepted = $this->resource->getAttribute('topic_accepted_message_id');

        return $accepted !== null
            && StoredValue::string((string) $this->resource->message_id) === StoredValue::string($accepted);
    }

    /**
     * A bounded plain-text excerpt of the matched body. Whitespace is collapsed and the
     * excerpt is truncated with an ellipsis — a portable snippet (no engine highlight
     * markup, which is a per-driver concern deferred with the FTS tuning pass).
     */
    private function snippet(): string
    {
        return ForumSearchReads::excerpt($this->resource->body_text);
    }
}
