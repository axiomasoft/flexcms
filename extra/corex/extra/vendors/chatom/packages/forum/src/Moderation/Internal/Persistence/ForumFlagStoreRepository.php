<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * Write side of the forum flag store: the once-per-user flag upsert and the
 * open-flag resolve. Opens no transactions and dispatches no events — it runs inside a
 * moderation operation's transaction and its Persist stage owns the lifecycle.
 *
 * The once-per-user rule is the database's job (UNIQUE message_id, flagger_member_id).
 * The flag write is an idempotent UPSERT keyed on that pair (a repeated flag by the
 * same reporter updates the same row instead of stacking a second), so a member can
 * never hold two live reports on one post.
 */
#[Internal]
final readonly class ForumFlagStoreRepository
{
    /**
     * Record (or refresh) a member's flag on a post. An UPSERT keyed on the unique
     * (message_id, flagger_member_id) pair is idempotent and re-flagging a resolved post
     * re-OPENS the reporter's flag (resolved_at/resolved_by cleared), so the queue sees
     * the fresh report. Returns the persisted row.
     */
    public function flag(string $messageId, ActorRef $flaggerMemberId, string $reason): ForumFlag
    {
        return ForumFlag::query()->updateOrCreate(
            attributes: [
                'message_id' => $messageId,
                'flagger_member_type' => $flaggerMemberId->type, 'flagger_member_id' => $flaggerMemberId->id,
            ],
            values: [
                'reason' => $reason,
                'resolved_at' => null,
                'resolved_by_member_type' => null, 'resolved_by_member_id' => null,
            ],
        );
    }

    /**
     * Resolve a single open flag by id — stamp resolved_at + resolved_by. A scoped
     * UPDATE over the OPEN set only, so re-resolving an already-resolved flag is a
     * zero-row no-op (idempotent). Returns the number of rows resolved (0 when the flag
     * is absent or already resolved).
     */
    public function resolve(string $flagId, ActorRef $resolverMemberId, Carbon $resolvedAt): int
    {
        return ForumFlag::query()
            ->whereKey($flagId)
            ->open()
            ->update([
                'resolved_at' => $resolvedAt,
                'resolved_by_member_type' => $resolverMemberId->type, 'resolved_by_member_id' => $resolverMemberId->id,
            ]);
    }

    /**
     * Resolve EVERY open flag on a post — the sweep a hide runs so the queue no longer
     * shows reports on an already-hidden post. A single scoped UPDATE over the open set;
     * returns the number of flags resolved.
     */
    public function resolveAllForMessage(string $messageId, ActorRef $resolverMemberId, Carbon $resolvedAt): int
    {
        return ForumFlag::query()
            ->forMessage($messageId)
            ->open()
            ->update([
                'resolved_at' => $resolvedAt,
                'resolved_by_member_type' => $resolverMemberId->type, 'resolved_by_member_id' => $resolverMemberId->id,
            ]);
    }
}
