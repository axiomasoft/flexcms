<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Http\Resources;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

/**
 * The API shape of a forum subscription. Read-only transformation of an
 * already-loaded ForumSubscription — no queries, no authorization here (the controller
 * scopes reads to the acting member). The enum-cast target_type/level serialize to
 * their string values.
 *
 * @mixin ForumSubscription
 */
#[Internal]
final class ForumSubscriptionResource extends JsonResource
{
    use FormatsTimestamps;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'member' => ['type' => $this->member_type, 'id' => StoredValue::string($this->member_id)],
            'target_type' => $this->target_type->value,
            'target_id' => (string) $this->target_id,
            'level' => $this->level->value,
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
        ];
    }
}
