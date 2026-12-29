<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Exceptions\DirectChannelsUnsupportedException;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;
use Ramsey\Uuid\Uuid;

/** The deterministic direct-channel identity and its storage constraint. */
#[Internal]
final class DirectChannels
{
    private const string DIRECT_NAMESPACE = '6f0f0b9a-7a4e-5d3c-9c2a-2b1f7e9d4c10';

    public function assertSupported(Space $space): void
    {
        $strategy = $space->idStrategyKey();

        if ($strategy !== 'uuid7') {
            throw DirectChannelsUnsupportedException::forSpace(space: $space->getId(), strategy: $strategy);
        }
    }

    public function id(Actor $first, Actor $second): string
    {
        $ids = [(string) $first->getChatomId(), (string) $second->getChatomId()];
        sort($ids);

        return Uuid::uuid5(self::DIRECT_NAMESPACE, implode(':', $ids))->toString();
    }
}
