<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Data\MessageMutationResult;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;

/** Per-actor tombstones, written under the existing channel/message lock. */
#[Internal]
final readonly class MessageHides
{
    public function __construct(private ReadStorage $storage) {}

    public function contains(SpaceId $space, string $messageId, ActorRef $actor): bool
    {
        return $this->storage->query($space, 'message_hides')->where('message_id',
            KeyShape::bind($this->storage->spaces->get($space)->idStrategyKey(), $messageId))
            ->where('actor_type', $actor->type)->where('actor_id', $actor->id)->exists();
    }

    public function hide(SpaceId $space, ?Message $message, ActorRef $actor, int $expectedRevision): MessageMutationResult
    {
        if (! $message instanceof Message || $message->trashed()) {
            return MessageMutationResult::rejected(MessageTransitionCode::InvalidIntent);
        }
        $id = Values::string($message->getKey());

        if ($this->contains($space, $id, $actor)) {
            return MessageMutationResult::unchanged($message);
        }

        if ($message->revision !== $expectedRevision) {
            return MessageMutationResult::rejected(MessageTransitionCode::StaleRevision);
        }
        $compiled = $this->storage->spaces->get($space);
        $this->storage->transactions->connection($space)->table($compiled->table('message_hides'))->insert([
            'message_id' => KeyShape::bind($this->storage->spaces->get($space)->idStrategyKey(), $id),
            'actor_type' => $actor->type, 'actor_id' => $actor->id, 'created_at' => now(),
        ]);

        return MessageMutationResult::created($message);
    }

    /** @param EloquentBuilder<covariant \Illuminate\Database\Eloquent\Model>|Builder $query */
    public function constrain(EloquentBuilder|Builder $query, SpaceId $space, ActorRef $actor, string $messageColumn): void
    {
        if ($messageColumn === 'id' && $query instanceof EloquentBuilder) {
            $messageColumn = $query->getModel()->qualifyColumn('id');
        }
        $hidden = $this->storage->query($space, 'message_hides', 'chatom_actor_hide')->selectRaw('1')
            ->whereColumn('chatom_actor_hide.message_id', $messageColumn)
            ->where('chatom_actor_hide.actor_type', $actor->type)->where('chatom_actor_hide.actor_id', $actor->id);
        $query->whereNotExists($hidden);
    }
}
