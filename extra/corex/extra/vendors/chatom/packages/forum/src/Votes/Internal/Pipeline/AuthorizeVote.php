<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Pipeline;

use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Services\ForumVoteAuthorization;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/**
 * forum.cast-vote / Authorize: channel MEMBERSHIP plus the InteractWithExtension grant on the topic's channel type
 * (and not muted). Self-vote is permitted — the author is not special-cased. Runs again in Reauthorize on the
 * locked channel row and seat (ForumActorGuard).
 */
#[Internal]
final readonly class AuthorizeVote implements Stage
{
    public function __construct(
        private ForumActorGuard $guard,
        private ForumVoteAuthorization $authorization,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof CastVoteCommand);

        $this->guard->assertOperation($context, $command->voter);
        $this->guard->assertInChannel($context, $command->message, 'channel_id', $command->channel);
        $this->guard->assertAllowed($this->authorization->canVote(channel: $command->channel, actor: $command->voter, context: $context));
    }
}
