<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Pipeline;

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistMembershipRole implements Stage
{
    public function __construct(private MembershipMutations $mutations) {}

    public function handle(OperationContext $context): void
    {
        $this->mutations->apply($context, 'change-role');
    }
}
