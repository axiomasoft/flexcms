<?php

declare(strict_types=1);

namespace Chatom\Poll\Enums;

use Chatom\Repair\Contracts\Projection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** The derived values the poll plugin can verify and rebuild with chatom:repair. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum PollProjection: string implements Projection
{
    /** Per-option vote tallies. */
    case Tally = 'PRJ-POLL-TALLY';
}
