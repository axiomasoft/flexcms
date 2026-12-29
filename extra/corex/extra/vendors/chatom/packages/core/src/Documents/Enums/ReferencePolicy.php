<?php

declare(strict_types=1);

namespace Chatom\Documents\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** How a node refers to the consumer's own source object. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ReferencePolicy: string
{
    /** A self-contained frozen copy of the source travels in the node. */
    case Snapshot = 'snapshot';

    /** A live pointer to the consumer's model is kept; render reads through. */
    case Reference = 'reference';

    /** Both a frozen snapshot and a live pointer are kept. */
    case Both = 'both';
}
