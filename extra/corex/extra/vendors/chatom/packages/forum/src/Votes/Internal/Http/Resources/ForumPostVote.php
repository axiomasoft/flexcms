<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Http\Resources;

use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Packman\Attributes\Internal;

/**
 * Builds the SHARED forum vote aggregate exposed on a post resource —
 * { score, up_count, down_count } from chatom_forum_message_vote_stats. It rides on
 * the MessageResource's space-extras hook (withSpaceExtras), so the forum adds its
 * aggregate to a post WITHOUT editing core's MessageResource: the block lands under
 * the resource's `extra.vote`. The per-viewer myVote is NOT here — that is the
 * viewer-scoped viewer_state.vote, merged separately so a cached shared resource never
 * carries one viewer's ballot.
 *
 * Pure shaping (no queries) — the stats are batch-loaded once by the controller and
 * looked up per message here.
 */
#[Internal]
final class ForumPostVote
{
    /**
     * The space-extras block for one post: { vote: { score, up_count, down_count } }
     * from the batch-loaded stats, all zero when the post carries no votes.
     *
     * @param  array<string, ForumMessageVoteStat>  $voteStats
     * @return array<string, mixed>
     */
    public static function extra(string $messageId, array $voteStats): array
    {
        $stat = $voteStats[$messageId] ?? null;

        if ($stat === null) {
            return ['vote' => ['score' => 0, 'up_count' => 0, 'down_count' => 0]];
        }

        return [
            'vote' => [
                'score' => $stat->score,
                'up_count' => $stat->up_count,
                'down_count' => $stat->down_count,
            ],
        ];
    }
}
