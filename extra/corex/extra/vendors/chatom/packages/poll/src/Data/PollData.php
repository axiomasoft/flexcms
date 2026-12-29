<?php

declare(strict_types=1);

namespace Chatom\Poll\Data;

use Chatom\Documents\Contracts\MessageNodePayload;
use Closure;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The typed `data` payload (poll CONFIG) for the `chatom.poll` extension node —
 * the question, its options and whether more than one may be picked. This is the
 * node-level contract the Vue renderer consumes verbatim:
 *
 *   { question: string, options: [{ id: string, label: string }], allowMultiselect: bool }
 *
 * Readonly payload DTO in the AttachmentData / CounterData style — the
 * package stays illuminate/* only (no spatie/laravel-data), exactly like core. The
 * INSTANCE state (tallies/totalVotes) lives on the child row, NOT here: this object
 * is the immutable configuration frozen into the document node when the poll is sent.
 *
 * fromArray() builds the typed object leniently; rules() is the gate the write
 * boundary (DocumentValidator) runs against the raw node `data` array and rejects
 * the whole send on failure (extension_payload_invalid).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
readonly class PollData implements MessageNodePayload
{
    /**
     * The smallest and largest number of options a poll may carry — a two-way
     * choice up to a ten-way one, the same bound rules() advertises.
     */
    public const int MIN_OPTIONS = 2;

    public const int MAX_OPTIONS = 10;

    /**
     * The hard cap on the question length, mirrored in rules().
     */
    public const int MAX_QUESTION_LENGTH = 255;

    /**
     * @param  array<int, PollOption>  $options
     */
    public function __construct(
        public string $question,
        public array $options,
        public bool $allowMultiselect = false,
    ) {}

    /**
     * Hydrate the payload from the decoded node `data` array. Lenient by design —
     * a malformed option degrades to an empty-id/empty-label PollOption and rules()
     * does the rejecting, so fromArray() never throws on shape.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawOptions = is_array($data['options'] ?? null) ? $data['options'] : [];

        $options = array_values(array_map(
            static fn (mixed $option): PollOption => PollOption::fromArray(
                is_array($option) ? $option : [],
            ),
            $rawOptions,
        ));

        return new self(
            question: is_string($data['question'] ?? null) ? $data['question'] : '',
            options: $options,
            allowMultiselect: (bool) ($data['allowMultiselect'] ?? false),
        );
    }

    /**
     * The payload as a plain decoded array, ready to freeze into the document node
     * attrs. The exact wire shape the renderer reads.
     *
     * @return array{question: string, options: array<int, array{id: string, label: string}>, allowMultiselect: bool}
     */
    public function toArray(): array
    {
        return [
            'question' => $this->question,
            'options' => array_map(
                static fn (PollOption $option): array => $option->toArray(),
                $this->options,
            ),
            'allowMultiselect' => $this->allowMultiselect,
        ];
    }

    /**
     * The option ids in declaration order — the allowlist a vote is validated
     * against in the handler (an unknown optionId is rejected).
     *
     * @return array<int, string>
     */
    public function optionIds(): array
    {
        return array_map(
            static fn (PollOption $option): string => $option->id,
            $this->options,
        );
    }

    /**
     * Whether $optionId names a real option of this poll — the handler's
     * unknown-option gate.
     */
    public function hasOption(string $optionId): bool
    {
        return in_array($optionId, $this->optionIds(), strict: true);
    }

    /**
     * Laravel validation rules for the node's `data` payload, run by the
     * DocumentValidator at the write boundary:
     *   - question: required, non-empty, capped.
     *   - options: 2..10, each with a non-empty string id and a non-empty label.
     *   - allowMultiselect: optional boolean.
     *
     * Option-id UNIQUENESS is enforced in a closure (a plain array rule cannot
     * express cross-element distinctness) so two options can never share an id —
     * the tally keys would collide.
     *
     * @return array<string, list<string|Closure(string, mixed, Closure(string): mixed): void>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.self::MAX_QUESTION_LENGTH],
            'options' => [
                'required',
                'array',
                'min:'.self::MIN_OPTIONS,
                'max:'.self::MAX_OPTIONS,
                $this->uniqueOptionIdsRule(),
            ],
            'options.*.id' => ['required', 'string', 'max:64'],
            'options.*.label' => ['required', 'string', 'max:255'],
            'allowMultiselect' => ['nullable', 'boolean'],
        ];
    }

    /**
     * A closure rule rejecting duplicate option ids: the tally is keyed by option
     * id, so two options sharing an id would silently merge their counts.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private function uniqueOptionIdsRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value)) {
                return;
            }

            $ids = array_filter(array_map(
                static fn (mixed $option): mixed => is_array($option) ? ($option['id'] ?? null) : null,
                $value,
            ), static fn (mixed $id): bool => is_string($id) && $id !== '');

            if (count($ids) !== count(array_unique($ids))) {
                $fail('The poll options must have unique ids.');
            }
        };
    }
}
