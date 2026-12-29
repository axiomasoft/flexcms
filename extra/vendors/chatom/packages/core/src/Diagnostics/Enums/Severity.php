<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** How serious a doctor finding is. Only an error fails `chatom:doctor`. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum Severity: string
{
    /** Something is broken: a write or a read can fail or go wrong. */
    case Error = 'error';

    /** Works, but needs attention before relying on the feature it names. */
    case Warning = 'warning';

    /** A fact worth knowing; nothing to fix. */
    case Info = 'info';
}
