<?php

declare(strict_types=1);

namespace Chatom\Outbox\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum DeliverySourceKind: string
{
    case Event = 'event';
    case Audit = 'audit';
}
