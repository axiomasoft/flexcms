<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Chatom\Actors\Contracts\Actor;
use Chatom\Audit\Enums\AuditAction;
use Packman\Attributes\Internal;

/** Blackboard fact: the audit record a moderation operation owes in Record before commit. */
#[Internal]
final readonly class ForumAuditEntry
{
    /** @param  array<string, string>  $target */
    public function __construct(
        public AuditAction $action,
        public Actor $actor,
        public array $target,
    ) {}
}
