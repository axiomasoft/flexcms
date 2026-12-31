<?php

declare(strict_types=1);

namespace Flex\Panels\Enums;

enum SlotConsistency: string
{
    case Atomic = 'atomic';
    case Outbox = 'outbox';
}
