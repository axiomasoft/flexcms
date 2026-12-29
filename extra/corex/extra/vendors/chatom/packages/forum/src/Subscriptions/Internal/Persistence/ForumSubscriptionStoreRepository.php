<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Packman\Attributes\Internal;

/**
 * Write side of the forum subscription store: the idempotent per-(member, target)
 * upsert of a level and the delete. Opens no transactions and dispatches no events —
 * it runs inside the subscription operations and each owns its lifecycle.
 *
 * The one-subscription-per-(member, target) rule is the DATABASE's job (UNIQUE
 * member_id, target_type, target_id). The upsert is keyed on that unique triple via
 * updateOrCreate, so a concurrent duplicate create collides on the constraint and
 * UPDATES the same row instead of inserting a second — never a read-then-check-then-write.
 */
#[Internal]
final readonly class ForumSubscriptionStoreRepository
{
    public function lockForTarget(ActorRef $memberId, ForumSubscriptionTarget $targetType, string $targetId): ?ForumSubscription
    {
        return ForumSubscription::query()->forTarget($memberId, $targetType, $targetId)->lockForUpdate()->first();
    }

    /**
     * Create or update the member's subscription on a target to $level. An UPSERT keyed
     * on the unique (member_id, target_type, target_id) triple: create sets the level,
     * a repeat with a new level switches it. Returns the resulting row.
     */
    public function upsert(
        ActorRef $memberId,
        ForumSubscriptionTarget $targetType,
        string $targetId,
        ForumSubscriptionLevel $level,
    ): ForumSubscription {
        return ForumSubscription::query()->updateOrCreate(
            attributes: [
                'member_type' => $memberId->type, 'member_id' => $memberId->id,
                'target_type' => $targetType->value,
                'target_id' => $targetId,
            ],
            values: [
                'level' => $level->value,
            ],
        );
    }

    /**
     * Delete the member's subscription on a target. Idempotent: deleting an absent
     * subscription is a no-op. Returns whether a row was removed.
     */
    public function delete(
        ActorRef $memberId,
        ForumSubscriptionTarget $targetType,
        string $targetId,
    ): bool {
        return ForumSubscription::query()
            ->forTarget($memberId, $targetType, $targetId)
            ->delete() > 0;
    }
}
