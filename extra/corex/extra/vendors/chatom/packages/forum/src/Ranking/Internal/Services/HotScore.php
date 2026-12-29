<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Services;

use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * Pure read-only evaluator of the topic feed ranking formulas (plan §ranking). It
 * persists nothing and takes no Request: given a topic's raw signal — the summed
 * vote score of its posts, its reply count, whether it has an accepted answer and
 * its creation time — it returns the two stored scores the feed sorts on.
 *
 * Formulas (Reddit-hot variant, decisions locked in the plan):
 *   quality = vote_score + 1.2·ln(1 + reply_count) + (accepted ? 2 : 0)
 *   hot     = sign(quality)·log10(max(|quality|, 1)) + (epoch(created_at) − 1134028003) / 45000
 *   top     = quality                                       (ALL-TIME cumulative quality)
 *
 * `vote_score` is the sum over the topic's posts of (up − down) taken from
 * forum_message_vote_stats.score. The Reddit epoch (1134028003) and decay divisor
 * (45000) are the canonical constants; the newer a topic, the larger its age term, so
 * a fresh topic outranks an older one of equal quality — that IS the time decay, and
 * because it is a function of the fixed created_at it recomputes deterministically
 * (running the reranker twice yields the same hot, keeping the command idempotent).
 *
 * DEFERRED (noted, not built): daily-period top (7/30/365-day rollups over
 * forum_topic_daily_stats). top_score here is the all-time cumulative quality only.
 */
#[Internal]
final readonly class HotScore
{
    /**
     * The Reddit hot-score epoch (2005-12-08 07:46:43 UTC). A class constant (not a
     * typed const — target PHP ^8.2) so the magic number lives in exactly one place.
     */
    public const int EPOCH = 1134028003;

    /**
     * The age-term divisor: ~45000 seconds (12.5h) per unit of the decay term, the
     * canonical Reddit value balancing quality against freshness.
     */
    public const int DECAY = 45000;

    /**
     * The accepted-answer bonus added to quality when a topic has an accepted answer.
     */
    public const float ACCEPTED_BONUS = 2.0;

    /**
     * The reply-count weight: a diminishing (logarithmic) reward for discussion volume
     * so a busy thread ranks above a quiet one without a long thread dominating votes.
     */
    public const float REPLY_WEIGHT = 1.2;

    /**
     * The topic's cumulative quality: summed post vote score, a logarithmic reply-count
     * reward and a flat accepted-answer bonus. This IS top_score (all-time).
     */
    public function quality(int $voteScore, int $replyCount, bool $hasAcceptedAnswer): float
    {
        return $voteScore
            + self::REPLY_WEIGHT * log(1 + max($replyCount, 0))
            + ($hasAcceptedAnswer ? self::ACCEPTED_BONUS : 0.0);
    }

    /**
     * The Reddit-variant hot score: the sign-preserving log of quality plus the
     * age term. Deterministic in (quality, created_at), so recomputing is idempotent.
     */
    public function hot(float $quality, Carbon $createdAt): float
    {
        $order = log10(max(abs($quality), 1));
        $sign = $quality <=> 0.0;
        $seconds = $createdAt->getTimestamp() - self::EPOCH;

        return $sign * $order + $seconds / self::DECAY;
    }
}
