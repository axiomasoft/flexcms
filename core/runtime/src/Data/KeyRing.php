<?php

declare(strict_types=1);

namespace Flex\Runtime\Data;

/**
 * Immutable decoded keyring snapshot cached per file identity by FileSecrets.
 */
final readonly class KeyRing
{
    /** @param array<string, string> $keys Map of key ID to raw decoded bytes. */
    public function __construct(
        public string $active,
        public array $keys,
    ) {}

    public function key(string $kid, int $minimumBytes, ?int $maximumBytes = null): ?string
    {
        if (preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $kid) !== 1 || ! array_key_exists($kid, $this->keys)) {
            return null;
        }

        $bytes = $this->keys[$kid];
        $len = strlen($bytes);
        if ($len < $minimumBytes || ($maximumBytes !== null && $len > $maximumBytes)) {
            return null;
        }

        return $bytes;
    }
}
