<?php

declare(strict_types=1);

namespace Flex\Outbox\DirtySet;

/**
 * Atomic claim issued by RedisDirtySetCoordinator Lua ZMPOP script.
 */
final readonly class DirtySetClaim
{
    public function __construct(
        public int $shard,
        public string $accountId,
        public int $dirtyScoreMs,
        public int $inflightExpiresAtMs,
        public string $token,
    ) {}
}
