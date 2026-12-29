<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\ReactionSummary;
use Chatom\Reactions\Data\RemoveReaction;
use Chatom\Reactions\Internal\Views\ReactionViewMapper;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ReactionsApi implements Reactions
{
    public function __construct(
        private ReactionService $reactions,
        private MessageRepository $messages,
        private ActorDirectory $actors,
        private ReactionViewMapper $views,
    ) {}

    public function add(AddReaction $command): void
    {
        $this->reactions->add(
            message: $this->message($command->message->value, $command->space?->value),
            actor: $this->actors->resolve($command->actor),
            emoji: $command->emoji,
        );
    }

    public function remove(RemoveReaction $command): void
    {
        $this->reactions->remove(
            message: $this->message($command->message->value, $command->space?->value),
            actor: $this->actors->resolve($command->actor),
            emoji: $command->emoji,
        );
    }

    public function summary(ReactionSummary $query): array
    {
        return $this->views->summary($this->reactions->summary(
            message: $this->message($query->message->value, $query->space?->value),
            for: $query->viewer instanceof ActorRef ? $this->actors->resolve($query->viewer) : null,
        )->all());
    }

    private function message(string $id, ?string $space): Message
    {
        return $this->messages->find($id, $space)
            ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
    }
}
