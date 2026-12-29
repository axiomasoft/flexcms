<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Packman\Attributes\Internal;
use RuntimeException;

/** Diagnostics contain only a stable code, never trigger or generated content. */
#[Internal]
final class AgentReplyException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($this->reason);
    }
}
