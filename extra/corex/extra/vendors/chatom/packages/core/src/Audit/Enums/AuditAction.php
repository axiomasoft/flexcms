<?php

declare(strict_types=1);

namespace Chatom\Audit\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Closed A24 actions (AUD-*).
 *
 * @api
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum AuditAction: string
{
    case Role = 'AUD-ROLE';
    case Remove = 'AUD-REMOVE';
    case Moderate = 'AUD-MODERATE';
    case Endpoint = 'AUD-ENDPOINT';
    case Repair = 'AUD-REPAIR';
    case Redrive = 'AUD-REDRIVE';
}
