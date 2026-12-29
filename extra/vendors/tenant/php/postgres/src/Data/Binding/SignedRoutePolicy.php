<?php

declare(strict_types=1);

namespace Tenant\Postgres\Data\Binding;

use InvalidArgumentException;
use Packman\Attributes\Api;

/** Verification policy for Ed25519 signed route descriptors and runtime TLS requirements. */
#[Api(since: '1.0')]
final readonly class SignedRoutePolicy
{
    /** @var array<string, int> */
    private const array SSL_MODE_RANK = [
        'disable' => 0,
        'allow' => 1,
        'prefer' => 2,
        'require' => 3,
        'verify-ca' => 4,
        'verify-full' => 5,
    ];

    public function __construct(
        public int $clockSkewSeconds = 0,
        public bool $requireExpiration = false,
        public ?string $minimumSslMode = null,
    ) {
        if ($clockSkewSeconds < 0 || $clockSkewSeconds > 300) {
            throw new InvalidArgumentException('clockSkewSeconds must be between 0 and 300.');
        }
        if ($minimumSslMode !== null && ! array_key_exists($minimumSslMode, self::SSL_MODE_RANK)) {
            throw new InvalidArgumentException(sprintf('Unsupported minimumSslMode "%s".', $minimumSslMode));
        }
    }

    public function meetsMinimumSslMode(?string $sslMode): bool
    {
        if ($this->minimumSslMode === null) {
            return true;
        }
        if ($sslMode === null || ! array_key_exists($sslMode, self::SSL_MODE_RANK)) {
            return false;
        }

        return self::SSL_MODE_RANK[$sslMode] >= self::SSL_MODE_RANK[$this->minimumSslMode];
    }
}
