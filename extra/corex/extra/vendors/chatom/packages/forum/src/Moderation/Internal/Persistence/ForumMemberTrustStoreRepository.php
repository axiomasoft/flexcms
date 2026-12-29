<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Models\ForumMemberTrust;
use Packman\Attributes\Internal;

/**
 * Write side of the forum trust-band store: the administered set of a member's trust
 * level and the seed of a first band row. Opens no transactions and dispatches no
 * events — it runs inside a caller's operation transaction and its Persist stage owns the
 * lifecycle.
 *
 * The band is STORED / administered — there is deliberately NO engagement-driven
 * recompute here (auto-promotion is DEFERRED). This repository only persists an
 * explicitly-chosen level.
 */
#[Internal]
final readonly class ForumMemberTrustStoreRepository
{
    /**
     * Set (upsert) a member's stored trust level. Creates the band row on first set and
     * overwrites the level on a subsequent set — the administered, idempotent write.
     */
    public function setLevel(ActorRef $memberId, int $level): ForumMemberTrust
    {
        return ForumMemberTrust::query()->updateOrCreate(
            attributes: ['member_type' => $memberId->type, 'member_id' => $memberId->id],
            values: ['level' => $level],
        );
    }
}
