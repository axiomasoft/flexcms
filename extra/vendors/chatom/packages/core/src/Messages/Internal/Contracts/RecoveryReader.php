<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Contracts;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Packman\Attributes\Internal;

/**
 * Current-rights read of one channel scope on the space connection.
 * History pagination, the private read mark, and the recovery checkpoint
 * stay distinct fields of the returned array.
 *
 * @phpstan-type RecoveryRead array{
 *     found: bool,
 *     space: string,
 *     active_member: bool,
 *     channel: array<string, mixed>|null,
 *     members: list<array<string, mixed>>,
 *     removed_members: list<array{type: string, id: string}>,
 *     messages: list<array<string, mixed>>,
 *     history_continuation: string|null,
 *     reactions: list<array<string, mixed>>,
 *     pins: list<array<string, mixed>>,
 *     nodes: list<array<string, mixed>>,
 *     viewer_read_position: int|null,
 *     high_position: int
 * }
 */
#[Internal]
interface RecoveryReader
{
    /**
     * @return RecoveryRead
     */
    public function read(string $spaceId, string $channelId, ActorRef $actorId, int $messageLimit, ?Actor $viewer = null): array;
}
