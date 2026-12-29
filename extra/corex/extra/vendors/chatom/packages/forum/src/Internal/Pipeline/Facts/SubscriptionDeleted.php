<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Packman\Attributes\Internal;

/** Blackboard fact: whether a subscription row existed and was removed. */
#[Internal]
final readonly class SubscriptionDeleted
{
    public function __construct(public bool $deleted) {}
}
