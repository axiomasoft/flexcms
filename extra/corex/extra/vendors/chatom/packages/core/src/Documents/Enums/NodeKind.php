<?php

declare(strict_types=1);

namespace Chatom\Documents\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Where a document node sits: on its own line between blocks, or inside a paragraph. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum NodeKind: string
{
    case Block = 'block';
    case Inline = 'inline';
}
