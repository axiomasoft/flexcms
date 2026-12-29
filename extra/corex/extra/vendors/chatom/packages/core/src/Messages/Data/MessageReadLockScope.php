<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use LogicException;
use Packman\Attributes\Api;

/** Opaque authority identity. It contains no service, connection, model or query. */
#[Api(since: '1.0')]
final readonly class MessageReadLockScope
{
    private function __construct() {}

    private function __clone() {}

    public function __serialize(): array
    {
        throw new LogicException('Read lock scopes cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Read lock scopes cannot be unserialized.');
    }
}
