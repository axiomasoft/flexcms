<?php

declare(strict_types=1);

namespace Chatom\Search\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ProjectionWriteResult: string
{
    case Applied = 'applied';
    case AlreadyApplied = 'already_applied';
    case Superseded = 'superseded';
}
