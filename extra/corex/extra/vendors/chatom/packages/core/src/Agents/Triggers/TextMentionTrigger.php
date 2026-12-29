<?php

declare(strict_types=1);

namespace Chatom\Agents\Triggers;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Explicit opt-in: triggers an agent whose typed handle `@type:id` appears in the text of the message.
 *
 * - The handle is the whole actor reference of the agent (`@bot:7`), never a bare id: `@7` and `@user:7` do not name
 *   `bot:7`.
 * - It is a token: not preceded by a word character or `@`, not followed by a word character, `.`, `:` or `-`, so
 *   `@bot:70`, `@bot:7-other` and `mail@bot:7` do not match.
 * - Text inside an inline code span (backticks), a fenced block and a quoted line (starting with `>`) is not read:
 *   quoting or showing a mention does not summon the agent.
 * - Whether the agent may answer at all stays with the agents stage: the policy is asked only for an agent that is a
 *   member of the channel, within the origin allowlist and the depth limit of its definition.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class TextMentionTrigger implements TriggerPolicy
{
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        $handle = preg_quote((string) $trigger->agent, '/');

        return preg_match('/(?<![\w@])@'.$handle.'(?![\w.:-])/u', $this->readable($trigger->message->body)) === 1;
    }

    /** The text without fenced blocks, inline code spans and quoted lines. */
    private function readable(string $body): string
    {
        $body = preg_replace('/```.*?(?:```|\z)/s', ' ', $body) ?? $body;
        $body = preg_replace('/`[^`\n]*`/', ' ', $body) ?? $body;

        return preg_replace('/^[ \t]*>.*$/m', ' ', $body) ?? $body;
    }
}
