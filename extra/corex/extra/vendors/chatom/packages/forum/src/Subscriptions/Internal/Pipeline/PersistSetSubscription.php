<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Events\ForumFact;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Persistence\ForumSubscriptionStoreRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/** forum.set-subscription / Persist: upserts the subscriber's row for the target at the requested level. */
#[Internal]
final readonly class PersistSetSubscription implements Stage
{
    public function __construct(
        private ForumSubscriptionStoreRepository $store,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof SetSubscriptionCommand);

        $subscription = $this->store->upsert(
            memberId: $this->actors->refOf($command->subscriber),
            targetType: $command->targetType,
            targetId: $command->targetId,
            level: $command->level,
        );
        $context->put($subscription);

        if (! $subscription->wasRecentlyCreated && ! $subscription->wasChanged('level')) {
            $context->markUnchanged();

            return;
        }
        $context->put(new ForumEventFacts([new ForumFact(
            'subscription.changed', 'forum/subscriptions/'.StoredValue::string($subscription->getKey()), [
                'subscription_id' => StoredValue::string($subscription->getKey()), 'target_type' => $command->targetType->value,
                'target_id' => $command->targetId, 'level' => $command->level->value,
            ])]));
    }
}
