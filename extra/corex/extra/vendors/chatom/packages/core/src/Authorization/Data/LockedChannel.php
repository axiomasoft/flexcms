<?php

declare(strict_types=1);

namespace Chatom\Authorization\Data;

use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Spaces\Data\SpaceId;
use LogicException;
use Packman\Attributes\Api;

/** Server-issued identity; authority is retained only in the active operation registry. */
#[Api(since: '1.0')]
final readonly class LockedChannel
{
    private function __construct(public ChannelSnapshot $snapshot, public string $operationId, public SpaceId $space) {}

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
