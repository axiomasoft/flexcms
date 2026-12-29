<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class PresenceSettings
{
    public function __construct(
        public int $heartbeatTtl,
        public int $typingTtl,
        public ?string $redisConnection = null,
        public ?string $cacheStore = null,
    ) {}
}
