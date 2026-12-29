<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Channels\Events\ChannelArchived;
use Chatom\Channels\Events\ChannelUpdated;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionInput;
use Chatom\Channels\Internal\Enums\ChannelTransitionCode;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Channels\Models\Channel;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

/** Channel transition persistence and the facts shared by its four intents. */
#[Internal]
final readonly class ChannelMutations
{
    public function __construct(private ChannelRepository $channels, private ChannelViewMapper $views, private SpaceRegistry $spaces) {}

    public function apply(OperationContext $context, string $verb): void
    {
        $input = $context->command();
        assert($input instanceof ChannelTransitionInput);
        $locked = $context->get(LockedChannelTransition::class)->channel;
        $attributes = match ($verb) {
            'archive' => $locked->archived_at === null ? ['archived_at' => now()] : [],
            'unarchive' => ['archived_at' => null],
            default => $input->attributes,
        };
        $result = $verb === 'delete'
            ? $this->channels->transitionChannelDelete($locked, $input->expectedRevision)
            : $this->channels->transitionChannelUpdate($locked, $attributes, $input->expectedRevision);
        $context->put(new TransitionOutcome($result));

        if ($result->code !== ChannelTransitionCode::Created) {
            $context->markUnchanged();

            return;
        }
        $event = $verb === 'update' ? OutboxEvent::ChannelUpdated : OutboxEvent::ChannelArchived;
        OutboxIntents::of($context)->add(event: $event, eventId: $event->value.':'.$input->channelId.':'.$input->expectedRevision, payload: $verb === 'update' ? ['channel_id' => $input->channelId, 'name' => $result->channel?->name] : ['channel_id' => $input->channelId, 'archived_at' => $verb === 'delete' ? now()->format(DATE_ATOM) : $result->channel?->archived_at?->format(DATE_ATOM)], topic: $input->channelId, resourceRevision: $input->expectedRevision + 1);

        if ($verb !== 'delete') {
            $channel = $result->channel;
            assert($channel instanceof Channel);
            $event = $verb === 'update'
                ? new ChannelUpdated(space: $context->space(), channel: $this->views->map($channel, $this->spaces->get($input->space)))
                : new ChannelArchived(space: $context->space(), channel: $this->views->map($channel, $this->spaces->get($input->space)), archived: $verb === 'archive');
            // Immutable owner fact for transactional projections; dispatch still waits for commit.
            $context->put($event);
            PendingEvents::of($context)->add(static fn (): ChannelUpdated|ChannelArchived => $event);
        }
    }
}
