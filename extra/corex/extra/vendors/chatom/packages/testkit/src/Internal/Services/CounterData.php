<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Documents\Contracts\MessageNodePayload;
use Packman\Attributes\Internal;

/**
 * Minimal stateful fixture payload for `test.counter`. Its label/count snapshot
 * exercises child-row persistence and action-driven tallies without coupling the
 * core test harness to a feature package.
 */
#[Internal]
final readonly class CounterData implements MessageNodePayload
{
    public function __construct(
        public string $label,
        public int $count = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            label: is_string($data['label'] ?? null) ? $data['label'] : '',
            count: is_int($data['count'] ?? null) ? $data['count'] : 0,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'count' => $this->count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:255'],
            'count' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
