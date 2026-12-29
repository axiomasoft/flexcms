<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Pipeline;

use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Services\ForumSubscriptionTargetValidator;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Authorize for forum.set-subscription and forum.delete-subscription. A subscription belongs to its subscriber, so the
 * command's subscriber must be the operation actor. Setting one additionally needs a target that exists and — for a
 * topic — the subscriber's membership of it (a 422, as before); deleting one touches only the actor's own row. Runs
 * again in Reauthorize on the locked target row, and for a topic the locked channel row and seat.
 */
#[Internal]
final readonly class AuthorizeSubscription implements Stage
{
    public function __construct(
        private ForumActorGuard $guard,
        private ForumSubscriptionTargetValidator $validator,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        match (true) {
            $command instanceof SetSubscriptionCommand => $this->set($context, $command),
            $command instanceof DeleteSubscriptionCommand => $this->guard->assertOperation($context, $command->subscriber),
            default => throw new InvalidArgumentException('Unexpected subscription command '.$command::class.'.'),
        };
    }

    private function set(OperationContext $context, SetSubscriptionCommand $command): void
    {
        $this->guard->assertOperation($context, $command->subscriber);
        $this->validator->assertValid(
            subscriber: $command->subscriber,
            targetType: $command->targetType,
            targetId: $command->targetId,
            space: $context->space()->value,
            context: $context,
        );
    }
}
