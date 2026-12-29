<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Observable result of one intent expansion. Empty audience is terminal.
 */
#[Internal]
final readonly class FanoutOutcome
{
    /**
     * @param  list<string>  $deliveryIds
     */
    public function __construct(
        public string $eventId,
        public string $status,
        public int $eligibleCount,
        public bool $replayed,
        public array $deliveryIds,
    ) {}

    public function isTerminalEmpty(): bool
    {
        return $this->status === 'settled' && $this->eligibleCount === 0;
    }
}
