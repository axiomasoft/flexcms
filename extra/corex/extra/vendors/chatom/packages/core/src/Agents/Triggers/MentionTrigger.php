<?php

declare(strict_types=1);

namespace Chatom\Agents\Triggers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Triggers an agent the message mentions with a structured `mention` node: the node's target is an ActorRef, so a bot
 * and a user with the same id are different mentions.
 * Plain text such as `@bot:1` is not a mention here; {@see TextMentionTrigger} is the explicit opt-in for it.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MentionTrigger implements TriggerPolicy
{
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return array_any(
            $trigger->message->content->mentions(),
            static fn (ActorRef $mentioned): bool => $mentioned->equals($trigger->agent),
        );
    }
}
