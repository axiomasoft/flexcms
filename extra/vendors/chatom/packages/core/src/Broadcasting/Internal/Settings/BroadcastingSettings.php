<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class BroadcastingSettings
{
    public const int DEFAULT_MAX_PAYLOAD_BYTES = 8192;

    public function __construct(
        public int $maxPayloadBytes,
        public ?string $redisConnection = null,
        public ?string $echoConnection = null,
    ) {}
}
