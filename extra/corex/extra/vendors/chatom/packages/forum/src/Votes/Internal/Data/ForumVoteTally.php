<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Data;

use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * The recomputed up/down tally of a single post, read FROM the vote rows. The
 * intermediate shape PersistCastVote carries from the read repository (the recompute)
 * to the store repository (the aggregate upsert) and into the per-viewer projection —
 * keeping the count math in one place.
 *
 * score is derived (up − down); wilson is computed by WilsonScore so the formula lives
 * in exactly one evaluator.
 */
#[Internal]
final readonly class ForumVoteTally
{
    public function __construct(
        public int $upCount,
        public int $downCount,
        public ?Carbon $lastVoteAt = null,
    ) {}

    public function score(): int
    {
        return $this->upCount - $this->downCount;
    }
}
