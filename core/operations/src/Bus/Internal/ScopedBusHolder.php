<?php

declare(strict_types=1);

namespace Flex\Operations\Bus\Internal;

use Flex\Operations\OperationBus;
use Packman\Attributes\Internal;

#[Internal]
final class ScopedBusHolder
{
    public ?OperationBus $bus = null;
}
