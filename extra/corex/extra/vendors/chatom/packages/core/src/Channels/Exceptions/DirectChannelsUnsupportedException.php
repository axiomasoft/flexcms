<?php

declare(strict_types=1);

namespace Chatom\Channels\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * A direct (1:1) channel was requested on a space whose id strategy is not in the
 * uuid family. Deterministic DM ids are a UUIDv5 over the sorted member
 * pair, so they require a uuid key column: a bigint key would truncate the hash to
 * a collision (id=0) and a ulid key would reject the format. direct() is therefore
 * a uuid-only feature; switch the space to the uuid7 strategy to enable it.
 */
#[Api(since: '1.0')]
final class DirectChannelsUnsupportedException extends ChatomException
{
    public static function forSpace(string $space, string $strategy): self
    {
        return new self(
            ErrorCode::DirectChannelsUnsupported->value,
            ErrorCode::DirectChannelsUnsupported->category(),
            'direct()/deterministic DM ids require a uuid id strategy on space '
            ."[{$space}]; got [{$strategy}]. Switch the space to the uuid7 strategy "
            .'to use direct channels.',
        );
    }
}
