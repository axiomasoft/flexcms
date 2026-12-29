<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Http\Resources;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

/**
 * The API shape of a viewer's topic read watermark — the response of POST
 * /forum/topics/{slug}/read. Read-only transformation of the already-advanced
 * ForumTopicUserState. Exposes the effective (possibly-clamped, forward-only)
 * watermark so the client reconciles its optimistic read state against the
 * authoritative value.
 *
 * @mixin ForumTopicUserState
 */
#[Internal]
final class ForumTopicReadStateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'channel_id' => (string) $this->channel_id,
            'member' => ['type' => $this->member_type, 'id' => StoredValue::string($this->member_id)],
            'last_seen_post_number' => $this->last_seen_post_number,
            'last_read_at' => $this->last_read_at?->toIso8601String(),
            'notification_level' => $this->notification_level,
        ];
    }
}
