<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * Authoritative space and actor reloaded from a serialized ScopeIdentity on a
 * worker. Never holds Request, Container, or the original live models.
 */
#[Internal]
final readonly class RestoredScope
{
    public function __construct(
        public ScopeIdentity $identity,
        public Space $space,
        public Actor $actor,
    ) {}
}
