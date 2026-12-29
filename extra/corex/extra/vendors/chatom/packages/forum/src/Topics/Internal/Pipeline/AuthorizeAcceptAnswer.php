<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Pipeline;

use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Services\ForumTopicAuthorization;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/**
 * forum.accept-answer / Authorize: the acceptor must be an active MEMBER of the topic channel AND hold the
 * AcceptAnswer grant (and not be muted) — the same member+grant path the votes use. No creator-role shortcut. Runs
 * again in Reauthorize on the locked channel row and seat (ForumActorGuard).
 */
#[Internal]
final readonly class AuthorizeAcceptAnswer implements Stage
{
    public function __construct(
        private ForumActorGuard $guard,
        private ForumTopicAuthorization $authorization,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof AcceptAnswerCommand);

        $this->guard->assertOperation($context, $command->acceptor);
        $this->guard->assertInChannel($context, $command->topic, 'channel_id', $command->channel);
        $this->guard->assertAllowed($this->authorization->canAcceptAnswer(channel: $command->channel, actor: $command->acceptor, context: $context));
    }
}
