<?php

declare(strict_types=1);

namespace Flex\Access\Data;

use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use Flex\Access\Principal;
use Packman\Attributes\Api;

/** Carry the grant owner and any narrower capabilities of the caller through every decision. */
#[Api(since: '2.0')]
final readonly class AccessSubject
{
    public function __construct(
        public SubjectRef $owner,
        private ?Principal $actor = null,
    ) {}

    public function allows(PermissionKey $permission): bool
    {
        return ! $this->actor instanceof Principal || $this->actor->hasAbility($permission->local());
    }
}
