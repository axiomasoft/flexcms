<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Pure read-only evaluator of the Wilson 80% lower confidence bound — the
 * comment-best ranking key (plan §ranking: "Comment best: Wilson 80% lower bound,
 * z=1.281551565545"). It persists nothing and takes no Request: given up/down counts
 * it returns the lower bound of the up-vote proportion, so a post with 9/1 outranks
 * one with 90/40 only when the evidence supports it, and a single up-vote does not
 * beat 50/3.
 *
 * Formula (n = up + down, p = up/n):
 *   wilson = (p + z²/2n − z·√(p(1−p)/n + z²/4n²)) / (1 + z²/n)
 * With n = 0 there is no evidence, so wilson = 0 (kept off the top of ?sort=best).
 */
#[Internal]
final readonly class WilsonScore
{
    /**
     * The z-score for the 80% one-sided confidence interval. A class constant (not a
     * typed const — target PHP ^8.2) so the magic number lives in exactly one place.
     */
    public const float Z = 1.281551565545;

    /**
     * The Wilson 80% lower bound for $up positive of ($up + $down) total ballots.
     * Returns 0.0 when there are no ballots (n = 0): no evidence, no rank.
     */
    public function lowerBound(int $up, int $down): float
    {
        $n = $up + $down;

        if ($n <= 0) {
            return 0.0;
        }

        $z = self::Z;
        $p = $up / $n;

        $numerator = $p + (($z * $z) / (2 * $n))
            - $z * sqrt((($p * (1 - $p)) / $n) + (($z * $z) / (4 * $n * $n)));

        $denominator = 1 + (($z * $z) / $n);

        return $numerator / $denominator;
    }
}
