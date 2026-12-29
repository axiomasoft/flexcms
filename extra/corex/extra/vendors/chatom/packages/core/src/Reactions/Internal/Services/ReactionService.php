<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Exceptions\ReactionTransitionException;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Data\ReactionInput;
use Chatom\Reactions\Internal\Data\ReactionTransitionResult;
use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;

/**
 * Reactions with a denormalised summary on the message. Authorization is NOT
 * re-implemented here: it delegates to SenderAuthorization::canReact, which
 * enforces BOTH the channel-type reactions flag AND the role's AddReaction grant
 *. Adding/removing a reaction applies an incremental delta to the message's
 * reaction_summary (emoji => count) under the message lock, only on a real
 * transition, so reads never need to aggregate the rows; `chatom:repair`
 * (PRJ-REACTION) rebuilds drift.
 */
#[Internal]
final readonly class ReactionService
{
    public function __construct(
        private OperationRunner $runner,
        private OperationStarts $starts,
        private ChannelRepository $channels,
        private ReactionRepository $reactions,
        private SpaceRegistry $spaces,
    ) {}

    /**
     * Add an actor's reaction to a message (idempotent on
     * message+user+emoji), refresh the message's reaction_summary, and fire
     * ReactionAdded ONLY on a real transition — when the row was created. The same
     * actor re-adding the same emoji returns the existing row without re-firing the
     * event (event = state transition, not request).
     *
     * @throws ReactionNotAllowedException when the actor may not react (member,
     *                                     flag and grant rules in canReact).
     */
    public function add(Message $message, Actor $actor, string $emoji): Reaction
    {
        return $this->finishReactionMutation(
            message: $message, actor: $actor,
            result: $this->runReaction('reaction.add', $message, $actor, $emoji),
            onCreated: static function (): void {},
        );
    }

    /**
     * Remove an actor's reaction (idempotent), refresh the message's
     * reaction_summary, and fire ReactionRemoved ONLY on a real transition — when a
     * row was actually deleted. Removing a reaction that was never there succeeds
     * without firing the event (event = state transition, not request).
     */
    public function remove(Message $message, Actor $actor, string $emoji): void
    {
        $this->finishReactionRemove(
            message: $message, actor: $actor,
            result: $this->runReaction('reaction.remove', $message, $actor, $emoji),
            onCreated: static function (): void {},
        );
    }

    /**
     * The emoji => count summary for a message, optionally annotating which emojis
     * the given actor reacted with under a `me` key.
     *
     * @return Collection<string, array{count: int, me: bool}>
     */
    public function summary(Message $message, ?Actor $for = null): Collection
    {
        $space = $this->spaceOf($message);
        $messageId = Values::string($message->getKey());

        $counts = $this->reactions->summaryFor(messageId: $messageId, space: $space);

        $actor = $for instanceof Actor ? resolve(ActorDirectory::class)->refOf($for) : null;
        $mine = $actor instanceof ActorRef
            ? ($this->reactions->ownReactionsForViewer(messageIds: [$messageId], userId: $actor, space: $space)[$messageId] ?? [])
            : [];

        return collect($counts)->map(fn (int $count, string $emoji): array => [
            'count' => $count,
            'me' => in_array($emoji, $mine, strict: true),
        ]);
    }

    /**
     * @param  Closure(ReactionTransitionResult):void  $onCreated
     */
    private function finishReactionMutation(
        Message $message,
        Actor $actor,
        ReactionTransitionResult $result,
        Closure $onCreated,
    ): Reaction {
        $this->assertReactionOutcome(message: $message, actor: $actor, result: $result);

        if ($result->code === ReactionTransitionCode::Created) {
            $onCreated($result);
        }

        if (! $result->reaction instanceof Reaction) {
            throw ReactionTransitionException::fromOutcome(
                outcome: ReactionTransitionCode::InvalidIntent->value,
                message: 'Reaction transition on message ['.Values::string($message->getKey()).'] finished without a reaction row.',
            );
        }

        return $result->reaction;
    }

    /**
     * @param  Closure(): void  $onCreated
     */
    private function finishReactionRemove(
        Message $message,
        Actor $actor,
        ReactionTransitionResult $result,
        Closure $onCreated,
    ): void {
        $this->assertReactionOutcome(message: $message, actor: $actor, result: $result);

        if ($result->code === ReactionTransitionCode::Created) {
            $onCreated();
        }
    }

    private function assertReactionOutcome(
        Message $message,
        Actor $actor,
        ReactionTransitionResult $result,
    ): void {
        if ($result->code === ReactionTransitionCode::Unauthorized) {
            throw ReactionNotAllowedException::forMessage(
                "Actor [{$actor->getChatomId()}] may not react on message [".Values::string($message->getKey()).'].',
            );
        }

        if ($result->code === ReactionTransitionCode::InvalidIntent) {
            throw ReactionTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: 'Reaction transition on message ['.Values::string($message->getKey())."] was rejected [{$result->code->value}].",
            );
        }
    }

    private function runReaction(string $operation, Message $message, Actor $actor, string $emoji): ReactionTransitionResult
    {
        $space = $this->spaces->get($this->spaceOf($message));
        $channelId = Values::string($message->channel_id);
        $run = $this->runner->run($this->starts->for(
            operation: $operation, space: $space, actor: $actor,
            command: new ReactionInput(messageId: Values::string($message->getKey()), channelId: $channelId, space: $space->getId(), actor: $actor, emoji: $emoji),
            channelType: $this->channels->find(id: $channelId, space: $space->getId())?->type,
        ));
        $result = $run->get(TransitionOutcome::class)->result;
        assert($result instanceof ReactionTransitionResult);

        return $result;
    }

    /**
     * The space a message lives on, read from its discriminator column (null for
     * the default space).
     */
    private function spaceOf(Message $message): string
    {
        return $message->chatomSpaceId();
    }
}
