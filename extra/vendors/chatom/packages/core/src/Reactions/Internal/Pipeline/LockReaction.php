<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Data\ReactionInput;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockReaction implements Stage
{
    public function __construct(private ReactionRepository $reactions) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof ReactionInput);
        $context->put(new LockedReaction($this->reactions->lockReactionTransition(channelId: $input->channelId, messageId: $input->messageId, userId: resolve(ActorDirectory::class)->refOf($input->actor), emoji: $input->emoji, space: $input->space)));
    }
}
