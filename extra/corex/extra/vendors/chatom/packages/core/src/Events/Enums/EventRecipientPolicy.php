<?php

declare(strict_types=1);

namespace Chatom\Events\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Authorization policy for event delivery. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum EventRecipientPolicy: string
{
    case Channel = 'channel-v1';
    case Actor = 'actor-private-v1';
    case Moderators = 'channel-moderators-v1';
}
