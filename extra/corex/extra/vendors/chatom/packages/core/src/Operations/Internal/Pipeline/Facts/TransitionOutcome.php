<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Facts;

use Packman\Attributes\Internal;

#[Internal]
final readonly class TransitionOutcome
{
    public function __construct(public object $result) {}
}
