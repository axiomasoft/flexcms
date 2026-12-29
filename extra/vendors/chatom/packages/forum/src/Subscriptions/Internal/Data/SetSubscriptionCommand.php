<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Packman\Attributes\Internal;

/**
 * Command describing a subscription create/update: the subscriber, the target
 * (type + id) and the desired level. The single input of the forum.set-subscription
 * operation — built by the controller from the acting Actor + validated request,
 * never a Request itself.
 */
#[Internal]
final readonly class SetSubscriptionCommand
{
    public function __construct(
        public Actor $subscriber,
        public ForumSubscriptionTarget $targetType,
        public string $targetId,
        public ForumSubscriptionLevel $level,
    ) {}
}
