<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Pipeline;

use Chatom\Reactions\Internal\Data\ReactionTransitionContext;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockedReaction
{
    public function __construct(public ReactionTransitionContext $context) {}
}
