<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** The resource a committed plugin operation produced, e.g. ('forum_topic', '01J…'). */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ReceiptResource
{
    public function __construct(
        public ?string $type = null,
        public ?string $id = null,
    ) {}
}
