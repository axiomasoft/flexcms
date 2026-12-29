<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Contracts;

use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Computes the state of a plugin capability for one space at compile time (pure: no I/O).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CapabilityEvaluator
{
    /** @param array<string, mixed> $config */
    public function state(Space $space, array $config): CapabilityState;
}
