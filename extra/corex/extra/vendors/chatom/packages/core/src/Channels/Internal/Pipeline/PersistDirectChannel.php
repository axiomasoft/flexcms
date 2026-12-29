<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\OpenDirectInput;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistDirectChannel implements Stage
{
    public function __construct(private ChannelRepository $channels, private ChannelCreation $creation, private DirectChannels $direct) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof OpenDirectInput);
        $id = $this->direct->id($input->first, $input->second);
        $existing = $this->channels->findDirectChannel(channelId: $id, space: $input->space);

        if ($existing instanceof Channel) {
            $context->put(new TransitionOutcome($existing));
            $context->markUnchanged();

            return;
        }
        $channel = $this->channels->create(attributes: ['id' => $id, 'type' => 'direct', 'created_by_type' => resolve(ActorDirectory::class)->refOf($input->first)->type, 'created_by_id' => $input->first->getChatomId(), 'frozen' => true], space: $input->space);
        $seated = [
            $this->creation->seat(channel: $channel, userId: resolve(ActorDirectory::class)->refOf($input->first), role: MemberRole::Member, space: $input->space),
            $this->creation->seat(channel: $channel, userId: resolve(ActorDirectory::class)->refOf($input->second), role: MemberRole::Member, space: $input->space),
        ];
        $context->put(new TransitionOutcome($channel));
        $this->creation->record(context: $context, channel: $channel, seated: $seated, outbox: false);
    }
}
