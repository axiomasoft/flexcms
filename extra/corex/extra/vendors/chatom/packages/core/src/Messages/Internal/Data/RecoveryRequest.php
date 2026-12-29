<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Data;

use Packman\Attributes\Internal;

/**
 * Finite scope for one authoritative snapshot. The presented checkpoint is
 * opaque to callers: a version or freshness mismatch still returns a full
 * replacement and never an incremental replay.
 */
#[Internal]
final readonly class RecoveryRequest
{
    public function __construct(
        public string $channelId,
        public int $messageLimit = 50,
        public ?string $presentedCheckpoint = null,
    ) {}
}
