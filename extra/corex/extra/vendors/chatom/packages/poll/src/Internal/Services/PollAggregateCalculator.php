<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Services;

use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Internal\PollNode;
use Chatom\Poll\Internal\Support\StoredValue;
use Chatom\Poll\Models\Internal\PollExtension;
use Packman\Attributes\Internal;

/**
 * Shared pure poll domain calculation helpers used by PollHandler and PollTallyRebuilder:
 * config extraction from MessageSnapshot, incremental delta application, full tally
 * assembly, JSON canonicalization, and space key normalization.
 */
#[Internal]
final readonly class PollAggregateCalculator
{
    /**
     * Extract the frozen poll config from a message snapshot's matching extension node,
     * or null when no matching poll node exists in the snapshot.
     */
    public function configFromSnapshot(?MessageSnapshot $message, string $instanceId): ?PollData
    {
        foreach ($message?->content->extensionNodes() ?? [] as $attrs) {
            if (($attrs['ext'] ?? null) !== PollNode::SLUG || ($attrs['instanceId'] ?? null) !== $instanceId) {
                continue;
            }

            /** @var array<array-key, mixed> $data */
            $data = is_array($attrs['data'] ?? null) ? $attrs['data'] : [];

            return PollData::fromArray($data);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function instanceData(PollExtension $instance): array
    {
        $data = $instance->getAttribute('data');

        return is_array($data) ? StoredValue::map($data) : [];
    }

    public function primaryKey(PollExtension $instance): string|int
    {
        /** @var int|string|null $key Eloquent primary key, including a not-yet-persisted model. */
        $key = $instance->getKey();

        return $instance->getKeyType() === 'int' ? (int) $key : (string) $key;
    }

    public function bindKey(PollExtension $model, string $id): string|int
    {
        return $model->getKeyType() === 'int' ? (int) $id : $id;
    }

    /**
     * Apply per-option count deltas to an existing aggregate in O(options). Returns null
     * when prior tallies are uninitialized, incomplete, or would underflow, signalling the
     * caller to fall back to a full ballot count.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, int>  $deltas
     * @return array{tallies: array<string, int>, totalVotes: int}|null
     */
    public function applyDeltas(array $current, PollData $config, array $deltas): ?array
    {
        $existingTallies = $current['tallies'] ?? null;

        if (! is_array($existingTallies) || ! is_int($current['totalVotes'] ?? null)) {
            return null;
        }

        $tallies = [];
        $totalVotes = 0;

        foreach ($config->optionIds() as $optionId) {
            if (! is_int($existingTallies[$optionId] ?? null)) {
                return null;
            }

            $next = $existingTallies[$optionId] + ($deltas[$optionId] ?? 0);

            if ($next < 0) {
                return null;
            }

            $tallies[$optionId] = $next;
            $totalVotes += $next;
        }

        return [
            'tallies' => $tallies,
            'totalVotes' => $totalVotes,
        ];
    }

    /**
     * Assemble the denormalized aggregate { tallies, totalVotes } from raw per-option ballot
     * counts and an ordered list of declared option ids (zero-filling missing options).
     *
     * @param  array<string, int>  $counts
     * @param  list<string>  $optionIds
     * @return array{tallies: array<string, int>, totalVotes: int}
     */
    public function assembleAggregate(array $counts, array $optionIds): array
    {
        $tallies = [];
        $totalVotes = 0;

        foreach ($optionIds as $optionId) {
            $count = $counts[$optionId] ?? 0;
            $tallies[$optionId] = $count;
            $totalVotes += $count;
        }

        return [
            'tallies' => $tallies,
            'totalVotes' => $totalVotes,
        ];
    }

    /**
     * Preserve JSON scalar/list identity while ignoring database object-key ordering.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function canonical(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonical($value);
            }
        }

        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return $data;
    }
}
