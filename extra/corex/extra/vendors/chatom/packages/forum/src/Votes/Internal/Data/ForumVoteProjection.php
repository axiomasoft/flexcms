<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Data;

use Packman\Attributes\Internal;

/**
 * The per-viewer projection of a post's vote state — the optimistic-UI truth a vote
 * response returns and the read path merges under viewer_state.vote. It pairs the
 * viewer's OWN ballot (myVote: +1 | -1 | 0) with the SHARED aggregate
 * (score / up_count / down_count) so the client reconciles its optimistic update
 * against the authoritative numbers in one shape.
 *
 * myVote is viewer-scoped (never a stored column); the aggregate is shared (from
 * chatom_forum_message_vote_stats / the recomputed tally).
 */
#[Internal]
final readonly class ForumVoteProjection
{
    public function __construct(
        public int $myVote,
        public int $score,
        public int $upCount,
        public int $downCount,
    ) {}

    /**
     * The wire shape (snake_case, matching the post resource's vote block and the
     * read-path viewer_state.vote).
     *
     * @return array{myVote: int, score: int, up_count: int, down_count: int}
     */
    public function toArray(): array
    {
        return [
            'myVote' => $this->myVote,
            'score' => $this->score,
            'up_count' => $this->upCount,
            'down_count' => $this->downCount,
        ];
    }
}
