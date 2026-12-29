<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Pipeline;

use Chatom\Members\Internal\Data\MembershipTransitionContext;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockedMembership
{
    public function __construct(public MembershipTransitionContext $context) {}
}
