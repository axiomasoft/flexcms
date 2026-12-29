<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistNewChannel implements Stage
{
    public function __construct(private ChannelRepository $channels, private ChannelCreation $creation) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof CreateChannelInput);
        $space = $context->space()->value;
        $channel = $this->channels->create(attributes: ['type' => $input->type, 'name' => $input->name, 'title' => $input->title, 'created_by_type' => $input->createdBy->type, 'created_by_id' => $input->createdBy->id, 'settings' => $input->settings === [] ? null : ImmutableJson::object($input->settings), 'extra_data' => $input->extraData === [] ? null : ImmutableJson::object($input->extraData)], space: $space);
        $members = [];

        foreach ($input->memberIds as $id) {
            if ((string) $id !== (string) $input->createdBy) {
                $members[(string) $id] ??= $id;
            }
        }

        $seated = $this->channels->seatNewRoster(channel: $channel, owner: $input->createdBy, members: array_values($members), space: $space);
        $context->put(new TransitionOutcome($channel));
        $this->creation->record(context: $context, channel: $channel, seated: $seated, outbox: true);
    }
}
