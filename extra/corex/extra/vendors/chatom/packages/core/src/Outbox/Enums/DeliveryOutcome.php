<?php

declare(strict_types=1);

namespace Chatom\Outbox\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum DeliveryOutcome: string
{
    case Succeeded = 'succeeded';
    case Retry = 'retry';
    case PermanentFailure = 'permanent_failure';
    case Cancelled = 'cancelled';
    case Continued = 'continued';
}
