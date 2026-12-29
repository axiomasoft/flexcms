<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Pins\Exceptions\PinTransitionException;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinInput;
use Chatom\Pins\Internal\Data\PinTransitionResult;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

/**
 * Pinning a message in a channel. Authorization is not re-implemented here:
 * it resolves the actor's membership and the channel's type, then delegates the
 * grant decision to SenderAuthorization::allows with ChannelAction::PinMessage. A
 * non-member is a NotAMemberException, a member without the grant is an
 * ActionNotAllowedException — both 403, distinct error codes. Pinning is
 * idempotent on the channel+message unique key, and the pinned/unpinned facts are
 * dispatched only after the write commits.
 */
#[Internal]
final readonly class PinService
{
    public function __construct(
        private OperationRunner $runner,
        private OperationStarts $starts,
        private PaginationLimits $pagination,
        private PinRepository $pins,
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
        private SpaceRegistry $spaces,
    ) {}

    /**
     * Pin a message in its channel (idempotent on channel+message), then fire
     * MessagePinned after commit ONLY on a real transition — when the row was
     * created. A repeated pin returns the existing row without re-firing the event
     * (event = state transition, not request). Requires the actor to be a member
     * granted ChannelAction::PinMessage by the channel type.
     *
     * @throws NotAMemberException when the actor is not a member of the channel
     * @throws ActionNotAllowedException when the member lacks the PinMessage grant
     */
    public function pin(Message $message, Actor $actor): Pin
    {
        $space = $this->spaceOf($message);
        $channelId = Values::string($message->channel_id);
        $result = $this->runPin('pin.add', $message, $actor);
        $channel = $this->channels->find(id: $channelId, space: $space);

        if (! $channel instanceof Channel) {
            throw ActionNotAllowedException::forMessage("Unknown channel [{$channelId}].");
        }

        return $this->finishPinMutation(channel: $channel, message: $message, actor: $actor, result: $result, onCreated: static function (): void {});
    }

    /**
     * Unpin a message from its channel (idempotent: a missing pin is a no-op),
     * then fire MessageUnpinned after commit ONLY on a real transition — when a row
     * was actually deleted. Unpinning a non-pin succeeds without firing
     * the event (event = state transition, not request). Requires the actor to be a
     * member granted ChannelAction::PinMessage.
     *
     * @throws NotAMemberException when the actor is not a member of the channel
     * @throws ActionNotAllowedException when the member lacks the PinMessage grant
     */
    public function unpin(Message $message, Actor $actor): void
    {
        $space = $this->spaceOf($message);
        $channelId = Values::string($message->channel_id);
        $result = $this->runPin('pin.remove', $message, $actor);
        $channel = $this->channels->find(id: $channelId, space: $space)
            ?? throw ActionNotAllowedException::forMessage("Unknown channel [{$channelId}].");
        $this->finishPinRemove(channel: $channel, message: $message, actor: $actor, result: $result, onCreated: static function (): void {});
    }

    /**
     * Cursor-paginated pins of a channel, newest pin first, each with its message
     * eager-loaded. Membership/view is the caller's (controller's) precondition.
     *
     * @return CursorPaginator<int, Pin>
     */
    public function pinsFor(Channel $channel, ?string $cursor = null, ?int $limit = null, ?Actor $viewer = null): CursorPaginator
    {
        $spaceId = $this->spaceOf($channel);

        return $this->pins->paginateForChannel(
            channelId: Values::string($channel->getKey()),
            cursor: $cursor,
            limit: $limit ?? PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($spaceId))->defaultLimit,
            space: $spaceId,
            viewer: $viewer instanceof Actor ? resolve(ActorDirectory::class)->refOf($viewer) : null,
        );
    }

    /**
     * @param  Closure(PinTransitionResult):void  $onCreated
     */
    private function finishPinMutation(
        Channel $channel,
        Message $message,
        Actor $actor,
        PinTransitionResult $result,
        Closure $onCreated,
    ): Pin {
        $this->assertPinOutcome(channel: $channel, message: $message, actor: $actor, result: $result);

        if ($result->code === PinTransitionCode::Created) {
            $onCreated($result);
        }

        if (! $result->pin instanceof Pin) {
            throw PinTransitionException::fromOutcome(
                outcome: PinTransitionCode::InvalidIntent->value,
                message: 'Pin transition on channel ['.Values::string($channel->getKey()).'] finished without a pin row.',
            );
        }

        return $result->pin;
    }

    /**
     * @param  Closure(): void  $onCreated
     */
    private function finishPinRemove(
        Channel $channel,
        Message $message,
        Actor $actor,
        PinTransitionResult $result,
        Closure $onCreated,
    ): void {
        $this->assertPinOutcome(channel: $channel, message: $message, actor: $actor, result: $result);

        if ($result->code === PinTransitionCode::Created) {
            $onCreated();
        }
    }

    private function assertPinOutcome(
        Channel $channel,
        Message $message,
        Actor $actor,
        PinTransitionResult $result,
    ): void {
        if ($result->code === PinTransitionCode::Unauthorized) {
            $member = $this->authorization->memberOf(
                channelId: Values::string($channel->getKey()),
                userId: resolve(ActorDirectory::class)->refOf($actor),
                space: $this->spaceOf($channel),
            );

            if (! $member instanceof ChannelMember) {
                throw NotAMemberException::forMessage(
                    "Actor [{$actor->getChatomId()}] is not a member of channel [".Values::string($channel->getKey()).'].',
                );
            }

            throw ActionNotAllowedException::forMessage(
                "Actor [{$actor->getChatomId()}] may not pin messages in channel [".Values::string($channel->getKey()).'].',
            );
        }

        if ($result->code === PinTransitionCode::InvalidIntent) {
            throw PinTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: 'Pin transition on message ['.Values::string($message->getKey())."] was rejected [{$result->code->value}].",
            );
        }
    }

    private function runPin(string $operation, Message $message, Actor $actor): PinTransitionResult
    {
        $space = $this->spaces->get($this->spaceOf($message));
        $channelId = Values::string($message->channel_id);
        $run = $this->runner->run($this->starts->for(
            operation: $operation, space: $space, actor: $actor,
            command: new PinInput(messageId: Values::string($message->getKey()), channelId: $channelId, space: $space->getId(), actor: $actor),
            channelType: $this->channels->find(id: $channelId, space: $space->getId())?->type,
        ));
        $result = $run->get(TransitionOutcome::class)->result;
        assert($result instanceof PinTransitionResult);

        return $result;
    }

    /**
     * The space a model lives on, read from its discriminator attribute (null for
     * the default space).
     */
    private function spaceOf(Channel|Message $model): string
    {
        return $model->chatomSpaceId();
    }
}
