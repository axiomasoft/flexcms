<?php

declare(strict_types=1);

namespace Chatom\Agents\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class AgentReplyPruneResult
{
    public function __construct(
        public int $slots,
        public int $changes,
    ) {}
}
