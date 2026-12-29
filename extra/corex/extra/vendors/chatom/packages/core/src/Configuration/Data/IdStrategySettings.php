<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Schema\Enums\IdStrategy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class IdStrategySettings
{
    public function __construct(public IdStrategy $default) {}
}
