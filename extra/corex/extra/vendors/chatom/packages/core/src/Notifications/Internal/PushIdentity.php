<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\Actors\Data\ActorRef;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final class PushIdentity
{
    /** @param non-empty-list<string> $fields */
    public static function frame(array $fields): string
    {
        $frame = pack('N', count($fields));
        foreach ($fields as $field) {
            if ($field === '') {
                throw new InvalidArgumentException('PUSH_IDENTITY_EMPTY_FIELD');
            }
            $frame .= pack('N', strlen($field)).$field;
        }

        return $frame;
    }

    public static function parent(string $channel, string $driver): string
    {
        return hash('sha256', self::frame(['chatom.push.fanout', '1', $channel, $driver]));
    }

    public static function recipient(string $driver, ActorRef $actor, int $position): string
    {
        if ($position < 0) {
            throw new InvalidArgumentException('PUSH_JOIN_POSITION_INVALID');
        }

        return hash('sha256', self::frame(['chatom.push.recipient', '1', $driver, $actor->type, $actor->id, (string) $position]));
    }
}
