<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinTransitionContext;
use Chatom\Pins\Internal\Data\PinTransitionResult;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Persistence\SpaceBoundModel;
use Chatom\Spaces\Internal\Persistence\SpaceKeyBinder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\SqliteUniqueColumns;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Packman\Attributes\Internal;

/**
 * Eloquent-backed pin store/read, resolved space-aware. The model class
 * comes from the space's model map, so rows always land in the right schema. Opens
 * no transactions and dispatches no events.
 */
#[Internal]
final readonly class EloquentPinRepository implements PinRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SpaceRegistry $spaces,
        private SpaceKeyBinder $keys,
        private ChannelRepository $channels,
    ) {}

    public function lockPinTransition(
        string $channelId,
        string $messageId,
        ActorRef $pinnedBy,
        ?string $space = null,
    ): PinTransitionContext {
        $channel = $this->channels->lockChannelForSend(channelId: $channelId, space: $space);

        $member = $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where('actor_type', $pinnedBy->type)->where('actor_id', $pinnedBy->id)
            ->lockForUpdate()
            ->first();

        $model = $this->message(space: $space);
        $message = $model->newQuery()
            ->where($model->getKeyName(), $this->keys->bind($space, $messageId))
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->lockForUpdate()
            ->first();

        $pin = $this->query(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where('message_id', $this->keys->bind($space, $messageId))
            ->lockForUpdate()
            ->first();

        return new PinTransitionContext(
            channel: $channel,
            member: $member,
            message: $message,
            pin: $pin,
            pinnedBy: $pinnedBy,
            space: $space,
        );
    }

    public function transitionPin(PinTransitionContext $context): PinTransitionResult
    {
        if (! $context->message instanceof Message) {
            return PinTransitionResult::rejected(PinTransitionCode::InvalidIntent);
        }

        if ($context->message->trashed()) {
            return PinTransitionResult::rejected(PinTransitionCode::InvalidIntent);
        }

        if ($context->pin instanceof Pin) {
            return PinTransitionResult::unchanged($context->pin);
        }

        $pin = $this->query(space: $context->space);
        $pin->fill([
            'channel_id' => $this->keys->bind($context->space, Values::string($context->channel->getKey())),
            'message_id' => $this->keys->bind($context->space, Values::string($context->message->getKey())),
            'pinned_by_type' => $context->pinnedBy->type, 'pinned_by_id' => $context->pinnedBy->id,
            'pinned_at' => now(),
        ]);

        try {
            $this->transactions->run($this->spaces->get($context->space ?? 'default')->spaceId(), static fn (): bool => $pin->save());
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isPinIdentity($exception)) {
                throw $exception;
            }

            $existing = $this->query(space: $context->space)->newQuery()
                ->where('channel_id', $this->keys->bind($context->space, Values::string($context->channel->getKey())))
                ->where('message_id', $this->keys->bind($context->space, Values::string($context->message->getKey())))
                ->first();

            return PinTransitionResult::unchanged($existing);
        }

        return PinTransitionResult::created($pin);
    }

    public function transitionUnpin(PinTransitionContext $context): PinTransitionResult
    {
        if (! $context->message instanceof Message) {
            return PinTransitionResult::rejected(PinTransitionCode::InvalidIntent);
        }

        if (! $context->pin instanceof Pin) {
            return PinTransitionResult::unchanged();
        }

        $context->pin->delete();

        return PinTransitionResult::created($context->pin);
    }

    public function paginateForChannel(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
        ?ActorRef $viewer = null,
    ): CursorPaginator {
        $limit = PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($space ?? 'default'))->clamp($limit);

        $model = $this->query(space: $space);
        $message = $this->message($space);
        $shown = $message->newQuery()->select($message->getKeyName())->where('channel_id', $this->keys->bind($space, $channelId));
        ($viewer instanceof ActorRef ? MessageVisibility::forActor($viewer, SpaceId::from($space ?? 'default')) : MessageVisibility::stream())->constrain($shown);

        return $model->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            // A pin of a deleted, pending or hidden message is absent, as the message is from history.
            ->whereIn('message_id', $shown)
            ->with('message')
            ->latest('pinned_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor ?? '',
            );
    }

    private function isPinIdentity(UniqueConstraintViolationException $exception): bool
    {
        $columns = SqliteUniqueColumns::from($exception);

        if ($columns !== []) {
            sort($columns);

            return $columns === ['channel_id', 'message_id'];
        }

        $message = strtolower($exception->getPrevious()?->getMessage() ?? $exception->getMessage());

        return str_contains($message, 'channel_message_unique')
            || (str_contains($message, 'channel_id') && str_contains($message, 'message_id'));
    }

    /** A fresh model of the space's bound pin class. */
    private function query(?string $space): Pin
    {
        $pin = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'pin');
        assert($pin instanceof Pin);

        return $pin;
    }

    private function member(?string $space): ChannelMember
    {
        $member = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'member');
        assert($member instanceof ChannelMember);

        return $member;
    }

    private function message(?string $space): Message
    {
        $message = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'message');
        assert($message instanceof Message);

        return $message;
    }
}
