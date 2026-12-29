<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Data;

use Packman\Attributes\Internal;

/**
 * The raw ranking signal of a single topic, gathered by ForumRankingReadRepository
 * and consumed by the RecomputeTopicScoresService. It carries only the mutable
 * aggregates the formula needs — the summed post vote score (up − down across the
 * topic's posts) and the reply count — never a Request. Whether the topic has an
 * accepted answer and its created_at ride on the ForumTopic row itself, so they are
 * NOT duplicated here.
 */
#[Internal]
final readonly class TopicSignal
{
    public function __construct(
        public int $voteScore,
        public int $replyCount,
    ) {}
}
