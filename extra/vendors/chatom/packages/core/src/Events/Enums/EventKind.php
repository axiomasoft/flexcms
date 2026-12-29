<?php

declare(strict_types=1);

namespace Chatom\Events\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * How a wire family is recovered. Viewer projections are not domain facts.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum EventKind: string
{
    case DomainFact = 'domain_fact';
    case ViewerProjection = 'viewer_projection';
    case Ephemeral = 'ephemeral';
    case InProcess = 'in_process';
}
