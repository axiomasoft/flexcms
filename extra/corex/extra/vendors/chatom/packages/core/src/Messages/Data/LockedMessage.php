<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use LogicException;
use Packman\Attributes\Api;

/** Server-issued identity; authority is retained only in the active operation registry. */
#[Api(since: '1.0')]
final readonly class LockedMessage
{
    private function __construct(public MessageSnapshot $snapshot) {}

    private function __clone() {}

    public function __serialize(): array
    {
        throw new LogicException('Operation handles cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Operation handles cannot be unserialized.');
    }
}
