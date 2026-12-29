<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Http\Resources;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Taxonomy\Internal\Http\Resources\ForumTagResource;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Packman\Attributes\Internal;

/**
 * The API shape of a forum topic. Read-only transformation of an already-loaded
 * ForumTopic — no queries, no authorization here (the controller authorizes). The
 * post list is NOT embedded; it is returned alongside as a separate cursor-
 * paginated collection so the two read paths stay independent.
 *
 * Carries an optional per-viewer `viewer_state` block, mirroring how MessageResource
 * carries viewer_state on a post: the batched unread indicator (read status /
 * unread_count) the controller computes for the acting viewer from their watermark vs
 * the topic's latest post. It is SPARSE — null unless there is something unread (and
 * never for a muted topic) — so a cached shared resource never carries one viewer's
 * read state, and it is correct per DISTINCT viewer.
 *
 * @mixin ForumTopic
 */
#[Internal]
final class ForumTopicResource extends JsonResource
{
    use CollectsCursorPages;
    use FormatsTimestamps;

    /**
     * The acting viewer's per-topic viewer_state, batch-computed by the controller.
     * Null when there is nothing unread / the topic is muted (sparse), so it is
     * omitted from the payload.
     *
     * @var array<string, mixed>|null
     */
    private ?array $viewerState = null;

    /**
     * Message ids this viewer may not see (a deleted or moderation-withheld post): the stored
     * first/accepted pointers that name one are reported as null. The stored state is unchanged.
     *
     * @var list<string>
     */
    private array $maskedMessageIds = [];

    /**
     * @param  list<string>  $messageIds
     */
    public function withMaskedMessages(array $messageIds): self
    {
        $this->maskedMessageIds = $messageIds;

        return $this;
    }

    /**
     * Attach the acting viewer's viewer_state for this topic (batch-computed once for
     * the page), returning $this for chaining — the same shape MessageResource uses.
     *
     * @param  array<string, mixed>|null  $viewerState
     */
    public function withViewerState(?array $viewerState): self
    {
        $this->viewerState = $viewerState;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $topic = $this->resource;

        if (! $topic instanceof ForumTopic) {
            throw new LogicException('ForumTopicResource requires a ForumTopic.');
        }

        $firstMasked = $this->first_message_id !== null && in_array((string) $this->first_message_id, $this->maskedMessageIds, true);
        $acceptedMasked = $this->accepted_message_id !== null && in_array((string) $this->accepted_message_id, $this->maskedMessageIds, true);

        return [
            'channel_id' => (string) $this->channel_id,
            'slug' => $this->slug,
            'first_message_id' => $this->first_message_id !== null && ! $firstMasked ? (string) $this->first_message_id : null,
            'accepted_message_id' => $this->accepted_message_id !== null && ! $acceptedMasked ? (string) $this->accepted_message_id : null,
            'accepted_at' => $acceptedMasked ? null : $this->accepted_at?->toIso8601String(),
            'accepted_by' => $this->accepted_by_member_id === null || $acceptedMasked ? null : ['type' => $this->accepted_by_member_type, 'id' => StoredValue::string($this->accepted_by_member_id)],
            'forum_mode' => $this->forum_mode,
            'sort_mode' => $this->sort_mode,
            'view_count' => $this->view_count,
            'pinned_at' => $this->pinned_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'category_id' => $this->category_id === null ? null : (string) $this->category_id,
            'hot_score' => $this->hot_score,
            'top_score' => $this->top_score,
            'hot_rank_key' => $topic->hot_rank_key,
            'top_rank_key' => $topic->top_rank_key,
            'ranking_mode' => 'live',
            'needs_rerank' => $this->needs_rerank,
            'score_updated_at' => $this->score_updated_at?->toIso8601String(),
            'seo_meta' => $this->seo_meta,
            // Applied facet tags, only when the relation was eager-loaded (the topic
            // list does). Tags are facets — their presence here NEVER implies the
            // topic's visibility depends on them.
            'tags' => ForumTagResource::collection($this->whenLoaded('tags')),
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
            // The acting viewer's unread indicator, only when set (sparse): omitted
            // when there is nothing unread or the topic is muted, so a viewer with no
            // unread state contributes no block — correct per distinct viewer.
            'viewer_state' => $this->viewerState,
        ];
    }
}
