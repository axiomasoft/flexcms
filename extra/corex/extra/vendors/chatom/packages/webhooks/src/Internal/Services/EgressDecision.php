<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Result of one URL check. Pin is the address the client must connect to.
 */
#[Internal]
final readonly class EgressDecision
{
    public function __construct(
        public bool $allowed,
        public ?string $reason,
        public ?string $url = null,
        public ?string $host = null,
        public ?int $port = null,
        public ?string $pin = null,
    ) {}

    public static function allow(string $url, string $host, int $port, string $pin): self
    {
        return new self(allowed: true, reason: null, url: $url, host: $host, port: $port, pin: $pin);
    }

    public static function deny(string $reason): self
    {
        return new self(allowed: false, reason: $reason);
    }
}
