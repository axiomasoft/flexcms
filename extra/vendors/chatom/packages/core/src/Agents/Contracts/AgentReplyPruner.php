<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Carbon\CarbonInterface;
use Chatom\Agents\Data\AgentReplyPruneResult;
use Packman\Attributes\Api;

/** Batched TTL pruner for `chatom_agent_reply_slots` and `chatom_agent_reply_changes`. */
#[Api(since: '1.0')]
interface AgentReplyPruner
{
    public function prune(CarbonInterface $cutoff, int $batchSize = 500): AgentReplyPruneResult;
}
