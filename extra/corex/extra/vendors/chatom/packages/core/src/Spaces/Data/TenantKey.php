<?php

declare(strict_types=1);

namespace Chatom\Spaces\Data;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Packman\Attributes\Api;
use Stringable;

/**
 * The opaque key of the host's current tenant: never a model, a domain or a database name. Chatom uses it only to keep
 * cache keys, realtime channel names and queued jobs of two tenants apart.
 */
#[Api(since: '1.0')]
final readonly class TenantKey implements Stringable
{
    private function __construct(public string $value) {}

    public static function from(string $value): self
    {
        if ($value === '' || strlen($value) > 128) {
            throw InvalidCommandException::field(self::class, 'value', 'must be 1..128 bytes');
        }

        return new self(value: $value);
    }

    /**
     * The canonical dot-free form for cache keys and channel names: the key as is when it matches
     * `^[A-Za-z0-9_:@-]+$`, otherwise `~` + unpadded base64url of its bytes.
     */
    public function segment(): string
    {
        if (preg_match('/^[A-Za-z0-9_:@-]+$/', $this->value) === 1) {
            return $this->value;
        }

        return '~'.rtrim(strtr(base64_encode($this->value), '+/', '-_'), '=');
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
