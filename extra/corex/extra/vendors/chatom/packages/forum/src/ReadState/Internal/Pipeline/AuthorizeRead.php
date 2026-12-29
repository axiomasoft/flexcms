<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Pipeline;

use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Services\ForumReadStateAuthorization;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/**
 * forum.mark-read / Authorize: only an active member of the topic channel may move their own read watermark. Runs
 * again in Reauthorize on the locked channel row and seat (ForumActorGuard).
 */
#[Internal]
final readonly class AuthorizeRead implements Stage
{
    public function __construct(
        private ForumActorGuard $guard,
        private ForumReadStateAuthorization $authorization,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof MarkTopicReadCommand);

        $this->guard->assertOperation($context, $command->reader);
        $this->guard->assertInSpace($context, $command->channel);
        $this->guard->assertAllowed($this->authorization->canRead(channel: $command->channel, actor: $command->reader, context: $context));
    }
}
