<?php

declare(strict_types=1);

namespace Chatom\Repair\Data;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * One page of a projection scan: the ids in stable order, the cursor of the next page (null on the last one) and the
 * high-water mark that bounds the whole scan.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ScanPage
{
    /** @param list<string> $ids */
    public function __construct(
        public array $ids,
        public ?string $nextCursor,
        public string $highWater,
    ) {}
}
