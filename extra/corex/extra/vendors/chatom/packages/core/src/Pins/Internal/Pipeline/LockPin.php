<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinInput;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockPin implements Stage
{
    public function __construct(private PinRepository $pins) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof PinInput);
        $context->put(new LockedPin($this->pins->lockPinTransition(channelId: $input->channelId, messageId: $input->messageId, pinnedBy: resolve(ActorDirectory::class)->refOf($input->actor), space: $input->space)));
    }
}
