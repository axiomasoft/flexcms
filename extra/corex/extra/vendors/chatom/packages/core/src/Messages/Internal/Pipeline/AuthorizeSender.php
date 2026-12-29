<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeSender implements Stage
{
    public function __construct(
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($context->phase() === Phase::Reauthorize) {
            $entry = resolve(OperationHandles::class)->channel($context, $context->get(LockedChannel::class));
            $this->authorization->withLockedSeat($context->space()->value, $data->channelId, $context->actor(), $entry['member'],
                fn () => $this->authorize($context, $data));

            return;
        }

        $this->authorize($context, $data);
    }

    private function authorize(OperationContext $context, SendMessageInput $data): void
    {
        // Reauthorize decides on the seat as committed now, locked after the channel row LockChannel holds.
        $sender = resolve(ActorDirectory::class)->refOf($data->sender);
        $member = $context->phase() === Phase::Reauthorize
            ? $this->authorization->lockedMemberOf(channelId: $data->channelId, userId: $sender, space: $context->space()->value)
            : $this->authorization->memberOf(channelId: $data->channelId, userId: $sender, space: $data->space);

        if (! $member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Sender [{$data->sender->getChatomId()}] is not a member of channel [{$data->channelId}].",
            );
        }

        // Archived channels are read-only. The reauthorize run checks the channel row
        // LockChannel holds, so a send cannot commit after a concurrent archive; the run
        // before the transaction reads the channel, so an archived channel is refused
        // before any lock. Reauthorize runs before the receipt claim, so a replay is
        // refused there as well.
        $locked = $context->has(LockedSendChannel::class) ? $context->get(LockedSendChannel::class)->channel : null;
        $preloaded = $context->phase() === Phase::Authorize && $context->has(PreloadedChannel::class)
            ? $context->get(PreloadedChannel::class)->channel
            : null;
        $channel = $locked ?? $preloaded ?? $this->channels->find(id: $data->channelId, space: $data->space);
        $channelType = $context->channelType() ?? ($channel instanceof Channel ? $channel->type : 'messaging');

        if ($channel instanceof Channel) {
            $this->authorization->assertNotArchived($channel);
        }

        if ($this->authorization->isMuted($member)) {
            throw new MessageRejectedException(reason: RejectionCode::Muted);
        }

        if (! $this->authorization->allows(member: $member, action: ChannelAction::SendMessage, channelType: $channelType)) {
            throw new MessageRejectedException(reason: RejectionCode::NotAllowed);
        }

        if ($context->phase() === Phase::Reauthorize) {
            $context->put(resolve(ChannelAccess::class)->reauthorize($context, $context->get(LockedChannel::class), ChannelAction::SendMessage, ChannelAccessIntent::Write));
        }
    }
}
