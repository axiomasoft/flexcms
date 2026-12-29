<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageId;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\Services\PollAggregateCalculator;
use Chatom\Poll\Internal\Support\StoredValue;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use stdClass;

/**
 * Persistence adapter for poll instance rows and ballot rows: locked lookups,
 * aggregate saves, single/multiselect ballot writes with nested savepoints,
 * actor ballot reads, bounded ballot counts, and batched viewer projections.
 */
#[Internal]
final readonly class PollBallotRepository
{
    public function __construct(
        private SchemaSpaceResolver $spaces,
        private SpaceTransactions $transactions,
        private PollAggregateCalculator $calculator,
    ) {}

    public function findInstance(SpaceId $space, MessageId $messageId, string $instanceId, bool $forUpdate = false): PollExtension
    {
        $model = PollExtension::forSpace($this->spaces->resolve($space->value));
        $query = $model->newQuery()
            ->where('message_id', $this->calculator->bindKey($model, $messageId->value))
            ->where('instance_id', $instanceId);

        return ($forUpdate ? $query->lockForUpdate() : $query->sharedLock())->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveInstanceData(PollExtension $instance, array $data): void
    {
        $instance->setAttribute('data', $data);
        $instance->save();
    }

    /**
     * Persist the actor's ballots in chatom_poll_votes and return net count deltas by optionId.
     *
     * @param  array<int, string>  $chosen  validated, non-empty option ids
     * @return array<string, int>
     */
    public function writeVotes(SpaceId $space, PollExtension $instance, ActorRef $actor, array $chosen, bool $allowMultiselect): array
    {
        if (! $allowMultiselect) {
            return $this->writeSingleSelect(space: $space, instance: $instance, actor: $actor, optionId: $chosen[0]);
        }

        $deltas = [];
        foreach ($chosen as $optionId) {
            $delta = $this->toggleVote(space: $space, instance: $instance, actor: $actor, optionId: $optionId);

            if ($delta !== 0) {
                $deltas[$optionId] = ($deltas[$optionId] ?? 0) + $delta;
            }
        }

        return $deltas;
    }

    /**
     * Count ballots per option in bounded chunks under a shared lock so concurrent
     * reads stay current on PostgreSQL and MySQL without unbounded memory use.
     *
     * @return array<string, int>
     */
    public function countBallotsByOption(PollExtension $instance): array
    {
        $counts = $this->votes($instance)->newQuery()->toBase()
            ->where('poll_instance_id', $this->calculator->primaryKey($instance))
            ->select(['id', 'option_id'])
            ->sharedLock()
            ->lazyById(500)
            ->countBy(static fn (object $row): string => StoredValue::string($row->option_id))
            ->all();

        /** @var array<string, int> $result */
        $result = [];
        foreach ($counts as $optionId => $count) {
            $result[(string) $optionId] = StoredValue::integer($count);
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function actorBallots(PollExtension $instance, ActorRef $actor): array
    {
        /** @var array<int, string> $own The option_id column is a string. */
        $own = $this->votes($instance)->newQuery()->toBase()
            ->where('poll_instance_id', $this->calculator->primaryKey($instance))
            ->where('actor_type', $actor->type)
            ->where('actor_id', $actor->id)
            ->oldest()
            ->orderBy('id')
            ->sharedLock()
            ->pluck('option_id')
            ->all();

        return array_values($own);
    }

    /**
     * Batched read-path viewer ballot lookup across every poll instance on a page in ONE join query
     * per (space, actorType) group, keyed by (message_id, instance_id).
     *
     * @param  array<int, array{messageId: string, instanceId: string, space: string, actorType: string}>  $instances
     * @return array<string, array<string, array<string, mixed>>> messageId => instanceId => { voted, option_ids }
     */
    public function projectForViewer(string $viewerId, array $instances): array
    {
        if ($viewerId === '' || $instances === []) {
            return [];
        }

        $groups = [];
        $messageSpaces = [];
        foreach ($instances as $pair) {
            if (isset($messageSpaces[$pair['messageId']]) && $messageSpaces[$pair['messageId']] !== $pair['space']) {
                throw new InvalidArgumentException('A viewer projection cannot represent the same message id from different spaces.');
            }
            $messageSpaces[$pair['messageId']] = $pair['space'];
            $groups[$pair['space']."\0".$pair['actorType']][] = $pair;
        }

        if (count($groups) > 1) {
            /** @var array<string, array<string, array<string, mixed>>> $result */
            $result = [];
            foreach ($groups as $pairs) {
                foreach ($this->projectForViewer($viewerId, $pairs) as $messageId => $overlays) {
                    $result[$messageId] = array_replace($result[$messageId] ?? [], $overlays);
                }
            }

            return $result;
        }

        // The requested (message_id, instance_id) pairs — the child-row key.
        $wanted = [];
        $messageIds = [];
        $instanceIds = [];

        foreach ($instances as $instance) {
            $messageId = $instance['messageId'];
            $instanceId = $instance['instanceId'];

            if ($messageId === '' || $instanceId === '') {
                continue;
            }

            $wanted["{$messageId}\0{$instanceId}"] = true;
            $messageIds[$messageId] = $messageId;
            $instanceIds[$instanceId] = $instanceId;
        }

        if ($wanted === []) {
            return [];
        }

        $space = $this->spaces->resolve($instances[0]['space']);
        $votes = PollVote::forSpace($space);
        $votesTable = $votes->getTable();
        $instanceModel = PollExtension::forSpace($space);
        $instancesTable = $instanceModel->getTable();
        $boundMessageIds = [];
        foreach ($messageIds as $rawMessageId) {
            if (! $instanceModel->acceptsChatomKey($rawMessageId)) {
                continue;
            }
            $boundMessageIds[] = $this->calculator->bindKey($instanceModel, $rawMessageId);
        }

        if ($boundMessageIds === []) {
            return [];
        }

        // The base query builder (not the model builder) carries no per-model column
        // typing, so a joined SELECT over qualified columns stays type-clean while
        // mapping the page's (message_id, instance_id) nodes to their ballot rows in
        // ONE go. whereIn × whereIn is a SUPERSET of the requested pairs; we keep only
        // the real pairs below so a shared instance_id across messages can't leak.
        $rows = $votes->newQuery()->getQuery()
            ->join($instancesTable, "{$instancesTable}.id", '=', "{$votesTable}.poll_instance_id")
            ->whereIn("{$instancesTable}.message_id", $boundMessageIds)
            ->whereIn("{$instancesTable}.instance_id", array_values($instanceIds))
            ->where("{$votesTable}.actor_type", $instances[0]['actorType'])
            ->where("{$votesTable}.actor_id", $viewerId)
            ->orderBy("{$votesTable}.created_at")
            ->orderBy("{$votesTable}.id")
            ->get([
                "{$instancesTable}.message_id as message_id",
                "{$instancesTable}.instance_id as node_instance_id",
                "{$votesTable}.option_id as option_id",
            ]);

        /** @var array<string, array<string, array<int, string>>> $optionIds */
        $optionIds = [];

        /** @var Collection<int, object{message_id: int|string, node_instance_id: string, option_id: string}&stdClass> $rows */
        foreach ($rows as $row) {
            $messageId = (string) $row->message_id;
            $instanceId = $row->node_instance_id;

            if (! isset($wanted["{$messageId}\0{$instanceId}"])) {
                continue;
            }

            $optionIds[$messageId][$instanceId][] = $row->option_id;
        }

        $projection = [];

        foreach ($optionIds as $messageId => $byInstance) {
            foreach ($byInstance as $instanceId => $chosen) {
                $projection[$messageId][$instanceId] = [
                    'voted' => true,
                    'option_ids' => array_values($chosen),
                ];
            }
        }

        return $projection;
    }

    /**
     * Single-select: the actor holds at most one ballot. Re-voting the same option is
     * a no-op; switching options replaces the prior ballot and returns net deltas.
     *
     * @return array<string, int>
     */
    private function writeSingleSelect(SpaceId $space, PollExtension $instance, ActorRef $actor, string $optionId): array
    {
        $deltas = [];
        $instanceKey = $this->calculator->primaryKey($instance);
        $actorVotes = $this->votes($instance)->newQuery()
            ->where('poll_instance_id', $instanceKey)
            ->where('actor_type', $actor->type)
            ->where('actor_id', $actor->id);

        /** @var list<string> $existing */
        $existing = $actorVotes->clone()->pluck('option_id')->all();

        if ($existing === [$optionId]) {
            return [];
        }

        $removedOptions = array_values(array_filter(
            $existing,
            static fn (string $id): bool => $id !== $optionId,
        ));

        if ($removedOptions !== []) {
            $actorVotes->where('option_id', '!=', $optionId)->delete();
            foreach ($removedOptions as $removed) {
                $deltas[$removed] = ($deltas[$removed] ?? 0) - 1;
            }
        }

        if (! in_array($optionId, $existing, true)) {
            $key = [
                'poll_instance_id' => $instanceKey,
                'actor_type' => $actor->type,
                'actor_id' => $actor->id,
                'option_id' => $optionId,
            ];

            if ($this->insertVoteSavepoint($space, $instance, $key)) {
                $deltas[$optionId] = ($deltas[$optionId] ?? 0) + 1;
            }
        }

        return array_filter($deltas, static fn (int $delta): bool => $delta !== 0);
    }

    /**
     * Multiselect: toggle a single option for the actor — remove the ballot if it
     * exists, otherwise add it — returning +1, -1, or 0 on concurrent no-op.
     */
    private function toggleVote(SpaceId $space, PollExtension $instance, ActorRef $actor, string $optionId): int
    {
        $key = [
            'poll_instance_id' => $this->calculator->primaryKey($instance),
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'option_id' => $optionId,
        ];

        $deleted = StoredValue::integer($this->votes($instance)->newQuery()->where($key)->delete());

        if ($deleted > 0) {
            return -$deleted;
        }

        return $this->insertVoteSavepoint($space, $instance, $key) ? 1 : 0;
    }

    /**
     * Insert one ballot row inside a nested savepoint via SpaceTransactions so a
     * concurrent unique-key collision never aborts the outer transaction.
     *
     * @param  array<string, string|int>  $key
     */
    private function insertVoteSavepoint(SpaceId $space, PollExtension $instance, array $key): bool
    {
        $voteModel = $this->votes($instance);

        try {
            $this->transactions->run($space, static function () use ($voteModel, $key): void {
                $voteModel->newQuery()->create($key);
            });

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    private function votes(PollExtension $instance): PollVote
    {
        return PollVote::forSpace($instance->schemaSpace());
    }
}
