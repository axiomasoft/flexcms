<?php

declare(strict_types=1);

namespace Chatom\Search\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ProjectionMutationKind: string
{
    case Upsert = 'upsert';
    case Delete = 'delete';
}
