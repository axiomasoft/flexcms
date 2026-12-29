<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Packman\Attributes\Internal;

/**
 * Command describing a subscription delete: the subscriber and the target (type + id).
 * The single input shape for the forum.delete-subscription operation — built by the controller from
 * the acting Actor + validated request, never a Request itself.
 */
#[Internal]
final readonly class DeleteSubscriptionCommand
{
    public function __construct(
        public Actor $subscriber,
        public ForumSubscriptionTarget $targetType,
        public string $targetId,
    ) {}
}
