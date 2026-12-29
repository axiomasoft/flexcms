<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Authorize for forum.flag-post, forum.hide-post, forum.restore-post and forum.resolve-flag. Flagging asks for channel
 * membership only; hide, restore and resolve ask for membership plus the DeleteAnyMessage grant. A denied actor is a 403
 * and nothing is written. Runs again in Reauthorize on the locked channel row and seat (ForumActorGuard).
 */
#[Internal]
final readonly class AuthorizeModeration implements Stage
{
    public function __construct(
        private ForumActorGuard $guard,
        private ForumModerationAuthorization $authorization,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        match (true) {
            $command instanceof FlagPostCommand => $this->flag($context, $command),
            $command instanceof HidePostCommand => $this->moderate($context, $command->actor, $command->channel, $command->message),
            $command instanceof RestorePostCommand => $this->moderate($context, $command->actor, $command->channel, $command->message),
            $command instanceof ResolveFlagCommand => $this->resolve($context, $command),
            default => throw new InvalidArgumentException('Unexpected moderation command '.$command::class.'.'),
        };
    }

    private function flag(OperationContext $context, FlagPostCommand $command): void
    {
        $this->guard->assertOperation($context, $command->flagger);
        $this->guard->assertInChannel($context, $command->message, 'channel_id', $command->channel);
        $this->guard->assertAllowed($this->authorization->canFlag(channel: $command->channel, actor: $command->flagger, context: $context));
    }

    private function moderate(OperationContext $context, Actor $actor, ChannelSnapshot $channel, ?MessageSnapshot $message = null): void
    {
        $this->guard->assertOperation($context, $actor);

        if ($message instanceof MessageSnapshot) {
            $this->guard->assertInChannel($context, $message, 'channel_id', $channel);
        } else {
            $this->guard->assertInSpace($context, $channel);
        }
        $this->guard->assertAllowed($this->authorization->canModerate(channel: $channel, actor: $actor, context: $context));
    }

    private function resolve(OperationContext $context, ResolveFlagCommand $command): void
    {
        $this->guard->assertOperation($context, $command->resolver);
        $this->guard->flaggedPostIn($context, $command->flag, $command->channel);
        $this->guard->assertAllowed($this->authorization->canModerate(channel: $command->channel, actor: $command->resolver, context: $context));
    }
}
