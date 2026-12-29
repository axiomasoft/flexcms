<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\ReadState\Internal\Data\MarkReadInput;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockReader implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof MarkReadInput);

        // Marking read locks no channel for update, but it holds its seat while it looks at the target message, and an
        // edit, delete or reaction holds that message while it asks for the member's seat (a locking read): the
        // two deadlock on one member's seat and message. Taking the channel row first, shared so that readers still
        // run side by side, makes every operation meet the others there before it touches a seat or a message.
        $this->channels->lockChannelShared(channelId: $input->channelId, space: $input->space);
        $context->put(new LockedReader($this->channels->lockActiveMember(channelId: $input->channelId, userId: resolve(ActorDirectory::class)->refOf($input->reader), space: $input->space)));
    }
}
