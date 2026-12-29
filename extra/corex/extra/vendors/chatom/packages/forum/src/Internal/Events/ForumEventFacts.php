<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Events;

use Packman\Attributes\Internal;

/** Persist's immutable transition facts. No transport or handler state belongs here. */
#[Internal]
final readonly class ForumEventFacts
{
    /** @param list<ForumFact> $events */
    public function __construct(public array $events) {}

    /** @param array<string, mixed> $data */
    public static function topic(string $name, string $topic, array $data, ?int $revision = null): self
    {
        return new self([new ForumFact($name, 'forum/topics/'.$topic, $data, $revision)]);
    }
}
