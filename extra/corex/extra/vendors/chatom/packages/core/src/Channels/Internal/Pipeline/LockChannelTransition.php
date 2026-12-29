<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockChannelTransition implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof ChannelTransitionInput);
        $context->put(new LockedChannelTransition($this->channels->lockChannelTransition(channelId: $input->channelId, space: $input->space)));
    }
}
