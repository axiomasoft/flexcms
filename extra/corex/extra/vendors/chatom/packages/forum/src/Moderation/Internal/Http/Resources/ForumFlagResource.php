<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Http\Resources;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

/**
 * The API shape of a forum flag. Read-only transformation of an already-loaded
 * ForumFlag — no queries, no authorization here (the controller grant-gates the
 * moderation queue). Serves both the flag-created response and the moderation queue
 * list. resolved_at is null while the flag is OPEN.
 *
 * @mixin ForumFlag
 */
#[Internal]
final class ForumFlagResource extends JsonResource
{
    use CollectsCursorPages;
    use FormatsTimestamps;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'message_id' => (string) $this->message_id,
            'flagger' => ['type' => $this->flagger_member_type, 'id' => StoredValue::string($this->flagger_member_id)],
            'reason' => $this->reason,
            'resolved_at' => $this->isoAttribute('resolved_at'),
            'resolved_by' => $this->resolved_by_member_id !== null
                ? ['type' => $this->resolved_by_member_type, 'id' => StoredValue::string($this->resolved_by_member_id)]
                : null,
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
        ];
    }
}
