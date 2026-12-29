<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Members\Internal\Data\MembershipInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockMembership implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof MembershipInput);
        $context->put(new LockedMembership($this->channels->lockMembershipTransition(channelId: $input->channelId, userId: resolve(ActorDirectory::class)->refOf($input->member), space: $input->space)));
    }
}
