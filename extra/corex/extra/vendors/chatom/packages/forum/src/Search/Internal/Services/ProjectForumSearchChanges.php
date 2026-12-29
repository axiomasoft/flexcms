<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Services;

use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Pipeline\Facts\ModeratedPost;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Search\SearchProjectionSource;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ProjectForumSearchChanges implements Stage
{
    public function __construct(private ForumSearchProjector $projector, private SearchProjectionSource $source) {}

    public function handle(OperationContext $context): void
    {
        $message = $context->has(ModeratedPost::class)
            ? $context->get(ModeratedPost::class)->message : $context->get(LockedMessage::class)->snapshot;
        $this->projector->project($message);

        if ($context->has(ForumEventFacts::class)) {
            foreach ($context->get(ForumEventFacts::class)->events as $event) {
                $previous = $event->data['previous_accepted_message_id'] ?? null;

                if (is_string($previous) && $previous !== $message->id->value) {
                    $old = $this->source->find($context->space(), MessageId::from($previous));

                    if ($old instanceof MessageSnapshot) {
                        $this->projector->project($old);
                    }
                }
            }
        }
    }
}
