<?php

declare(strict_types=1);

namespace Chatom\Poll\Data;

use Packman\Attributes\Api;

/**
 * One choice in a poll: a stable `id` (the vote `value` and the tally key) and a
 * human `label`. A tiny `final readonly` value object nested inside PollData so the
 * options array stays typed end-to-end rather than a bag of loose arrays.
 *
 * The id is the durable contract: votes and tallies key on it, so it must survive a
 * label edit. Like its parent it is hand-rolled (illuminate/* only).
 */
#[Api(since: '1.0')]
final readonly class PollOption
{
    public function __construct(
        public string $id,
        public string $label,
    ) {}

    /**
     * Build an option from a decoded `{id, label}` array, leniently — an absent or
     * non-string field degrades to an empty string and PollData::rules() rejects it.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: is_string($data['id'] ?? null) ? $data['id'] : '',
            label: is_string($data['label'] ?? null) ? $data['label'] : '',
        );
    }

    /**
     * @return array{id: string, label: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
        ];
    }
}
