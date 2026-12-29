<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Chatom\Messages\Data\MessageSnapshot;
use Packman\Attributes\Internal;

/** Immutable post state after a core-owned hide or restore transition. */
#[Internal]
final readonly class ModeratedPost
{
    public function __construct(public MessageSnapshot $message) {}
}
