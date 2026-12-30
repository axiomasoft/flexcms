<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Inbox\Data;

use DateTimeImmutable;
use FlexCMS\Notifications\Delivery\Data\RecipientReference;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NotificationRef
{
    public function __construct(
        public string $id,
        public RecipientReference $recipient,
        public string $eventType,
        public string $revision,
        public ?DateTimeImmutable $readAt,
        public ?DateTimeImmutable $cancelledAt,
        public ?EntityReference $related,
    ) {}
}
