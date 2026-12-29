<?php

declare(strict_types=1);

namespace Chatom\Repair\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A24 outcomes for AUD-REPAIR / AUD-REDRIVE.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum RepairOutcome: string
{
    case DryRun = 'dry-run';
    case Applied = 'applied';
    case Refused = 'refused';
    case Suppressed = 'suppressed';
    case Delivered = 'delivered';
}
