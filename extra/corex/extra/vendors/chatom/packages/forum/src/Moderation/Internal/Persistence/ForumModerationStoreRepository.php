<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Packman\Attributes\Internal;

/**
 * Write side of the append-only moderator audit store. Opens no transactions and
 * dispatches no events — it runs inside a moderation operation's transaction and its
 * Persist stage owns the lifecycle.
 *
 * The table is APPEND-ONLY: this repository only ever INSERTS a decision row; it never
 * updates or deletes one. Each hide/restore/resolve accretes exactly one row recording
 * the status transition (prev_status -> new_status) and who acted.
 */
#[Internal]
final readonly class ForumModerationStoreRepository
{
    /**
     * Append one audit row for a moderator decision. The status transition is captured
     * as prev_status -> new_status (both nullable, e.g. a resolve-flag records no status
     * change). Returns the persisted row.
     */
    public function record(
        string $messageId,
        string $action,
        ActorRef $actorId,
        ?string $prevStatus = null,
        ?string $newStatus = null,
        ?string $reasonCode = null,
        ?string $note = null,
    ): ForumModerationAction {
        return ForumModerationAction::query()->create([
            'message_id' => $messageId,
            'action' => $action,
            'actor_type' => $actorId->type, 'actor_id' => $actorId->id,
            'prev_status' => $prevStatus,
            'new_status' => $newStatus,
            'reason_code' => $reasonCode,
            'note' => $note,
        ]);
    }
}
