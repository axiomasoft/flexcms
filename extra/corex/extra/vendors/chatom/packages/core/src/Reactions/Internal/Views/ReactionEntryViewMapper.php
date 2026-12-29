<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Views;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageId;
use Chatom\Reactions\Data\ReactionEntryView;
use Chatom\Reactions\Models\Reaction;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ReactionEntryViewMapper
{
    public function map(Reaction $reaction): ReactionEntryView
    {
        $createdAt = $reaction->getAttribute('created_at');

        return new ReactionEntryView(
            id: Values::string($reaction->getKey()),
            message: MessageId::from($reaction->message_id),
            actor: ActorRef::of($reaction->actor_type, $reaction->actor_id),
            emoji: Values::string($reaction->emoji),
            createdAt: $createdAt instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($createdAt) : null,
        );
    }
}
