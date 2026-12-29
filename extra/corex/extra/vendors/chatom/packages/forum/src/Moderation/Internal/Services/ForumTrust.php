<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Settings\ForumModerationSettings;
use Chatom\Forum\Moderation\Internal\Models\ForumMemberTrust;
use Chatom\Forum\Moderation\Internal\Persistence\ForumMemberTrustReadRepository;
use Packman\Attributes\Internal;

/**
 * Read-only evaluator of a member's STORED trust level — the thin band that
 * narrows/expands the RBAC grant for the pre-publish pipeline gates (layer 2 of the
 * 3-layer moderation model). It persists nothing and accepts no Request.
 *
 * The band is default-OFF by design: a member with a stored
 * chatom_forum_member_trust row returns that level; a member WITHOUT one inherits
 * config('chatom-forum.moderation.default_trust_level') — shipped HIGH so existing / unseeded
 * members are "trusted enough to post freely" and sit at or above every gate
 * threshold, leaving their behaviour unchanged.
 *
 * The stored level is administered, so engagement counters do not trigger
 * automatic promotion here.
 */
#[Internal]
final readonly class ForumTrust
{
    public function __construct(
        private ForumMemberTrustReadRepository $trust,
        private ForumModerationSettings $moderationSettings,
    ) {}

    /**
     * The member's effective trust level: their stored band level when a row exists,
     * else the configured default baseline. The single number the gates compare against
     * their thresholds.
     */
    public function levelFor(ActorRef $memberId): int
    {
        $band = $this->trust->findByMember($memberId);

        if ($band instanceof ForumMemberTrust) {
            return $band->level;
        }

        return $this->defaultLevel();
    }

    /**
     * Whether the member is AT OR ABOVE a threshold — i.e. trusted enough to skip a
     * gate. A gate that finds this true does nothing to the post.
     */
    public function isAtLeast(ActorRef $memberId, int $threshold): bool
    {
        return $this->levelFor($memberId) >= $threshold;
    }

    /**
     * The baseline level for a member without a stored band, from config. Shipped high
     * (100) so unseeded members are ungated.
     */
    private function defaultLevel(): int
    {
        return $this->moderationSettings->defaultTrustLevel;
    }
}
