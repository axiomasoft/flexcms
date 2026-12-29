<?php

declare(strict_types=1);

namespace Chatom\Notifications\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum PushDeliveryMode: string
{
    case Durable = 'durable';
}
