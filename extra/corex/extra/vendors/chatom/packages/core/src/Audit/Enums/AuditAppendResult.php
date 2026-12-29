<?php

declare(strict_types=1);

namespace Chatom\Audit\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum AuditAppendResult: string
{
    case Appended = 'appended';
    case AlreadyPresent = 'already_present';
}
