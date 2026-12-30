<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Attributes;

/**
 * Idempotency contract of an operation. `REQUIRED_JCS_*` variants bind the idempotency key
 * to the RFC 8785 (JCS) hash of the canonical input for the given retention window.
 */
enum IdempotencyPolicy: string
{
    case NONE = 'none';
    case OPTIONAL = 'optional';
    case REQUIRED_JCS_24H = 'required_jcs_24h';
    case REQUIRED_JCS_7D = 'required_jcs_7d';
    case REQUIRED_JCS_30D = 'required_jcs_30d';

    #[\NoDiscard]
    public function requiresKey(): bool
    {
        return match ($this) {
            self::REQUIRED_JCS_24H, self::REQUIRED_JCS_7D, self::REQUIRED_JCS_30D => true,
            self::NONE, self::OPTIONAL => false,
        };
    }

    /**
     * Retention window of the replay record in seconds, or null when no key is mandated.
     */
    #[\NoDiscard]
    public function retentionSeconds(): ?int
    {
        return match ($this) {
            self::REQUIRED_JCS_24H => 86_400,
            self::REQUIRED_JCS_7D => 604_800,
            self::REQUIRED_JCS_30D => 2_592_000,
            self::NONE, self::OPTIONAL => null,
        };
    }
}
