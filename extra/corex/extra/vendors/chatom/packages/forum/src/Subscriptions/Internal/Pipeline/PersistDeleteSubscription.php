<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Events\ForumFact;
use Chatom\Forum\Internal\Pipeline\Facts\SubscriptionDeleted;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Subscriptions\Internal\Persistence\ForumSubscriptionStoreRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/** forum.delete-subscription / Persist: removes the subscriber's row for the target; deleting nothing is an unchanged run. */
#[Internal]
final readonly class PersistDeleteSubscription implements Stage
{
    public function __construct(
        private ForumSubscriptionStoreRepository $store,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof DeleteSubscriptionCommand);
        $subscription = $this->store->lockForTarget($this->actors->refOf($command->subscriber), $command->targetType, $command->targetId);

        $deleted = $this->store->delete(
            memberId: $this->actors->refOf($command->subscriber),
            targetType: $command->targetType,
            targetId: $command->targetId,
        );

        if (! $deleted) {
            $context->markUnchanged();
        }

        $context->put(new SubscriptionDeleted($deleted));

        if ($deleted && $subscription instanceof ForumSubscription) {
            $context->put(new ForumEventFacts([new ForumFact(
                'subscription.deleted', 'forum/subscriptions/'.StoredValue::string($subscription->getKey()), [
                    'subscription_id' => StoredValue::string($subscription->getKey()), 'target_type' => $command->targetType->value,
                    'target_id' => $command->targetId,
                ])]));
        }
    }
}
