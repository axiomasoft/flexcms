<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Pipeline;

use Chatom\Pins\Internal\Data\PinTransitionContext;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockedPin
{
    public function __construct(public PinTransitionContext $context) {}
}
