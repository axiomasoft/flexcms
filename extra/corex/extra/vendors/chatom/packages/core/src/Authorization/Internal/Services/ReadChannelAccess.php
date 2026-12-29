<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Data\AccessDecision;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\ReceiptChannelReads;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ReadChannelAccess implements ChannelAccess
{
    public function __construct(
        private ChannelRepository $channels,
        private ActorDirectory $actors,
        private ChannelPolicies $policies,
        private Authorizer $authorization,
        private OperationHandles $handles,
        private TransactionEpochs $epochs,
        private SenderAuthorization $seats,
        private MemberViewMapper $members,
        private ReceiptChannelReads $receiptReads,
    ) {}

    public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool
    {
        if ($this->receiptReads->applies($space, $actor)) {
            try {
                $row = $this->channels->lockChannelTransition($channel->value, $space->value);
            } catch (ChannelNotFoundException) {
                return false;
            }
        } else {
            $row = $this->channels->find($channel->value, $space->value);
        }

        return $row instanceof Channel && ! $row->trashed() && $this->policies->forChannel($row)->view($this->actors->resolve($actor), $row);
    }

    public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision
    {
        $row = $this->channels->find($channel->value, $space->value);

        if (! $row instanceof Channel || ! $this->policies->forChannel($row)->view($this->actors->resolve($actor), $row)) {
            return new AccessDecision(false, 'channel_not_found');
        }
        $allowed = $this->authorization->can($actor, $action, $channel, $space);

        if ($allowed && $action === ChannelAction::UpdateChannel) {
            $allowed = $this->policies->forChannel($row)->update($this->actors->resolve($actor), $row);
        }

        return new AccessDecision($allowed, $allowed ? null : 'action_not_allowed');
    }

    public function lock(OperationContext $context, ChannelId $channel): LockedChannel
    {
        return $this->handles->lockChannel($context, $channel);
    }

    public function reauthorize(OperationContext $context, LockedChannel $channel, ?GrantableAction $action, ChannelAccessIntent $intent = ChannelAccessIntent::Read): AuthorizedChannel
    {
        $this->epochs->assertOperation($context, [Phase::Reauthorize]);
        $entry = $this->handles->channel($context, $channel);
        $row = $entry['row'];
        $member = $entry['member'];

        if ($row->trashed() || $member === null) {
            throw ActionNotAllowedException::forMessage('Channel access requires current active membership.');
        }

        if ($intent === ChannelAccessIntent::Write) {
            $this->seats->assertNotArchived($row);
        }
        $allowed = $this->seats->withLockedSeat($context->space()->value, $channel->snapshot->id->value, $context->actor(), $member, function () use ($context, $channel, $row, $action): bool {
            $actor = $this->actors->resolve($context->actor());
            $policy = $this->policies->forChannel($row);

            return $policy->view($actor, $row)
                && (! $action instanceof GrantableAction || $this->authorization->can($context->actor(), $action, $channel->snapshot->id, $context->space()))
                && ($action !== ChannelAction::UpdateChannel || $policy->update($actor, $row));
        }, $row);

        if (! $allowed || ($action instanceof GrantableAction && $this->seats->isMuted($member))) {
            throw ActionNotAllowedException::forMessage('Current channel policy or grant denies the action.');
        }
        $snapshot = $channel->snapshot;
        $view = $this->members->map($member);
        $authorized = (Closure::bind(static fn (): AuthorizedChannel => new AuthorizedChannel($snapshot, $view, $action, $intent), null, AuthorizedChannel::class))();
        $this->handles->authorize($context, $channel, $authorized);

        return $authorized;
    }
}
