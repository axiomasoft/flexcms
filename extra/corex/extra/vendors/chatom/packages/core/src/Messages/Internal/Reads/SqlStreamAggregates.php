<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Internal\Services\CompiledSections;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageStreamCursor;
use Chatom\Messages\Data\OwnedMessageMetric;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Messages\Internal\Persistence\MessageHides;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use stdClass;

#[Internal]
final class SqlStreamAggregates implements MessageStreamAggregates
{
    /** @var array<string, list<string>> */
    private array $validatedOwnedCache = [];

    public function __construct(
        private readonly ReadStorage $storage,
        private readonly MessageReadLocks $locks,
        private readonly CompiledSchema $schema,
        private readonly PluginContributions $plugins,
        private readonly Container $app,
    ) {}

    /**
     * @param  list<ChannelId>  $channels
     * @return list<string>
     */
    private function ids(SpaceId $space, array $channels, MessageReadConsistency $consistency, ?MessageReadLockScope $locks): array
    {
        ReadInputs::bounded($channels, ChannelId::class);

        if ($consistency === MessageReadConsistency::CurrentLocked) {
            if (! $locks instanceof MessageReadLockScope) {
                throw new LogicException('CurrentLocked requires an active covering read scope.');
            }
            // Validate even empty requests, rather than letting stale authority appear usable.
            $this->locks->assertValid($locks, $space, $channels);
        }

        return array_map(static fn (ChannelId $channel): string => $channel->value, $channels);
    }

    private function stream(SpaceId $space): Builder
    {
        return $this->storage->query($space, 'messages', 'aggregate_message')->whereNull('aggregate_message.deleted_at')
            ->whereIn('aggregate_message.status', SqlMessageListing::streamStatuses());
    }

    public function counts(SpaceId $space, array $channels, MessageReadConsistency $consistency = MessageReadConsistency::Snapshot, ?MessageReadLockScope $locks = null): array
    {
        $ids = $this->ids($space, $channels, $consistency, $locks);
        $counts = array_fill_keys($ids, 0);

        $bindings = $ids === [] ? [] : ReadStorage::bindings($this->storage->spaces->get($space)->idStrategyKey(), $channels);
        if ($bindings === []) {
            return $counts;
        }
        $query = $this->stream($space)->whereIn('aggregate_message.channel_id', $bindings);

        if ($consistency === MessageReadConsistency::Snapshot) {
            foreach ($query->select('aggregate_message.channel_id')->selectRaw('count(*) as aggregate_value')->groupBy('aggregate_message.channel_id')->get() as $row) {
                $counts[Values::string($row->channel_id)] = Values::integer($row->aggregate_value);
            }

            return $counts;
        }
        $this->lockedChunks($query, ['aggregate_message.id'], ['aggregate_message.id', 'aggregate_message.channel_id'],
            function (stdClass $row) use (&$counts): void {
                $counts[Values::string($row->channel_id)]++;
            });

        return $counts;
    }

    public function ordinal(SpaceId $space, ChannelId $channel, MessageId $message): ?int
    {
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();
        if (! KeyShape::accepts($strategy, $channel->value) || ! KeyShape::accepts($strategy, $message->value)) {
            return null;
        }
        $channelKey = KeyShape::bind($strategy, $channel->value);
        $messageKey = KeyShape::bind($strategy, $message->value);
        $stream = $this->stream($space)->where('aggregate_message.channel_id', $channelKey);
        $target = (clone $stream)->where('aggregate_message.id', $messageKey)->first(['aggregate_message.created_at']);

        if ($target === null) {
            return null;
        }

        return $stream
            ->where(fn (Builder $query) => $query->where('aggregate_message.created_at', '<', $target->created_at)
                ->orWhere(fn (Builder $tie) => $tie->where('aggregate_message.created_at', $target->created_at)->where('aggregate_message.id', '<=', $messageKey)))
            ->count();
    }

    public function cursorAtOrdinal(SpaceId $space, ChannelId $channel, int $ordinal): ?MessageStreamCursor
    {
        if ($ordinal < 1) {
            return null;
        }
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();
        if (! KeyShape::accepts($strategy, $channel->value)) {
            return null;
        }
        $row = $this->stream($space)->where('aggregate_message.channel_id', KeyShape::bind($strategy, $channel->value))
            ->oldest('aggregate_message.created_at')->orderBy('aggregate_message.id')->offset($ordinal - 1)->first(['aggregate_message.id', 'aggregate_message.created_at']);

        return $row === null ? null : new MessageStreamCursor(MessageId::from(Values::string($row->id)), new DateTimeImmutable(Values::string($row->created_at), new DateTimeZone('UTC')));
    }

    public function countsAfterCursors(SpaceId $space, array $cursors, ?ActorRef $viewer = null): array
    {
        $ids = $this->ids($space, array_map(ChannelId::from(...), array_keys($cursors)), MessageReadConsistency::Snapshot, null);
        ReadInputs::bounded(array_values(array_filter($cursors, static fn (mixed $cursor): bool => $cursor !== null)), MessageStreamCursor::class);
        $counts = array_fill_keys($ids, 0);

        if ($cursors === []) {
            return $counts;
        }
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();
        $valid = [];
        foreach ($ids as $id) {
            $cursor = $cursors[$id];
            if (KeyShape::accepts($strategy, $id) && ($cursor === null || KeyShape::accepts($strategy, $cursor->message->value))) {
                $valid[$id] = $cursor;
            }
        }
        if ($valid === []) {
            return $counts;
        }
        $query = $this->stream($space)->where(function (Builder $query) use ($valid, $strategy): void {
            foreach ($valid as $id => $cursor) {
                $query->orWhere(function (Builder $channel) use ($id, $cursor, $strategy): void {
                    $channel->where('aggregate_message.channel_id', KeyShape::bind($strategy, $id));

                    if ($cursor !== null) {
                        $channel->where(fn (Builder $after) => $after->where('aggregate_message.created_at', '>', $cursor->createdAt)
                            ->orWhere(fn (Builder $tie) => $tie->where('aggregate_message.created_at', $cursor->createdAt)
                                ->where('aggregate_message.id', '>', KeyShape::bind($strategy, $cursor->message->value))));
                    }
                });
            }
        });

        if ($viewer instanceof ActorRef) {
            resolve(MessageHides::class)->constrain($query, $space, $viewer, 'aggregate_message.id');
        }
        foreach ($query->select('aggregate_message.channel_id')->selectRaw('count(*) as aggregate_value')->groupBy('aggregate_message.channel_id')->get() as $row) {
            $counts[Values::string($row->channel_id)] = Values::integer($row->aggregate_value);
        }

        return $counts;
    }

    public function visibleIds(SpaceId $space, array $references, MessageReadConsistency $consistency = MessageReadConsistency::Snapshot, ?MessageReadLockScope $locks = null): array
    {
        ReadInputs::bounded($references, MessageReferenceId::class);
        $channels = [];
        foreach ($references as $reference) {
            $channels[$reference->channel->value] = $reference->channel;
        }
        $this->ids($space, array_values($channels), $consistency, $locks);

        if ($references === []) {
            return [];
        }
        $filter = $this->storage->referenceFilter($space, $references, 'aggregate_message');
        if (! $filter instanceof Closure) {
            return [];
        }
        $query = $this->stream($space)->where($filter);
        $found = [];

        if ($consistency === MessageReadConsistency::CurrentLocked) {
            $this->lockedChunks($query, ['aggregate_message.id'], ['aggregate_message.id'],
                function (stdClass $row) use (&$found): void {
                    $found[Values::string($row->id)] = true;
                });
        } else {
            $found = array_fill_keys(Values::strings($query->pluck('aggregate_message.id')->all()), true);
        }
        $ordered = [];
        foreach ($references as $requested) {
            if (isset($found[$requested->message->value])) {
                $ordered[$requested->message->value] ??= $requested->message;
            }
        }

        return array_values($ordered);
    }

    public function sumOwnedMetric(Builder $ownedRows, SpaceId $space, array $channels, OwnedMessageMetric $metric, MessageReadConsistency $consistency = MessageReadConsistency::Snapshot, ?MessageReadLockScope $locks = null): array
    {
        $ids = $this->ids($space, $channels, $consistency, $locks);
        $sums = array_fill_keys($ids, 0);

        if ($ids === []) {
            return $sums;
        }
        $primary = $this->validateOwnedRows($ownedRows, $space, $metric, $consistency);
        $bindings = ReadStorage::bindings($this->storage->spaces->get($space)->idStrategyKey(), $channels);
        if ($bindings === []) {
            return $sums;
        }
        $query = clone $ownedRows;
        $messages = $this->storage->spaces->get($space)->table('messages');
        $value = $metric->ownerAlias.'.'.$metric->integerValueColumn;
        $query->join($messages.' as aggregate_message', 'aggregate_message.id', '=', $metric->ownerAlias.'.'.$metric->messageIdColumn)
            ->whereNull('aggregate_message.deleted_at')->whereIn('aggregate_message.status', SqlMessageListing::streamStatuses())
            ->whereIn('aggregate_message.channel_id', $bindings);

        if ($consistency === MessageReadConsistency::Snapshot) {
            $query->select(['aggregate_message.channel_id as aggregate_channel_id', $value.' as owned_metric_value']);
            $grouped = $this->storage->transactions->connection($space)->query()->fromSub($query, 'owned_metric_rows')
                ->select('aggregate_channel_id')->selectRaw('sum(owned_metric_value) as aggregate_value')->groupBy('aggregate_channel_id');
            foreach ($grouped->get() as $row) {
                $sums[Values::string($row->aggregate_channel_id)] = Values::integer($row->aggregate_value);
            }

            return $sums;
        }
        $keys = array_map(static fn (string $column): string => $metric->ownerAlias.'.'.$column, $primary);
        $selected = ['aggregate_message.channel_id', $value.' as owned_metric_value'];
        foreach ($keys as $index => $key) {
            $selected[] = $key.' as owned_key_'.$index;
        }
        $this->lockedChunks($query, $keys, $selected,
            function (stdClass $row) use (&$sums): void {
                $sums[Values::string($row->channel_id)] += Values::integer($row->owned_metric_value);
            }, true);

        return $sums;
    }

    /** @return list<string> Primary key columns for CurrentLocked; empty for Snapshot. */
    private function validateOwnedRows(Builder $query, SpaceId $space, OwnedMessageMetric $metric, MessageReadConsistency $consistency): array
    {
        $this->storage->assertConnection($query, $space);

        if (! is_string($query->from) || preg_match('/^([A-Za-z_][A-Za-z0-9_.]*)(?: as ([A-Za-z_][A-Za-z0-9_]*))?$/Di', $query->from, $match) !== 1
            || ($match[2] ?? $match[1]) !== $metric->ownerAlias || ($query->columns !== null && $query->columns !== ['*'])
            || ($query->joins ?? []) !== [] || ($query->groups ?? []) !== [] || ($query->havings ?? []) !== [] || ($query->orders ?? []) !== [] || $query->limit !== null
            || $query->offset !== null || $query->groupLimit !== null || ($query->unions ?? []) !== []
            || $query->unionLimit !== null || $query->unionOffset !== null || ($query->unionOrders ?? []) !== []
            || $query->distinct !== false || $query->lock !== null || $query->fetchUsing !== []
            || (((array) $query)["\0*\0afterQueryCallbacks"] ?? []) !== []
            || $query->aggregate !== null || $query->beforeQueryCallbacks !== []) {
            throw new InvalidArgumentException('Owned metric requires one declared owner table and only an owned WHERE predicate.');
        }
        $compiledSpace = $this->storage->spaces->get($space);
        while ($compiledSpace->aliasOfId() !== null) {
            $compiledSpace = $this->storage->spaces->get(SpaceId::from($compiledSpace->aliasOfId()));
        }
        $runtime = $this->app->make(RuntimeDefinitions::class);
        $connection = $this->storage->transactions->connection($space);
        $cacheKey = implode(':', [
            (string) spl_object_id($runtime),
            (string) spl_object_id($this->schema),
            $compiledSpace->getId(),
            $connection->getName() ?? '',
            $match[1],
            $consistency->value,
        ]);

        if (isset($this->validatedOwnedCache[$cacheKey])) {
            return $this->validatedOwnedCache[$cacheKey];
        }

        $schemaSpace = $this->schema->space($compiledSpace->getId());
        $ownerComponents = [];
        $sections = new CompiledSections($runtime->settings, $runtime->schema, $runtime->unsafePaths);
        foreach ($this->plugins->graph()->schemaOwners as $class => $owner) {
            $ownerComponents[Values::makeAs($this->app, $class, SchemaComponent::class, ['sections' => $sections])->id()] = $owner;
        }
        $declared = array_any($this->schema->tableOwners(), fn (string $component, $logical): bool => $schemaSpace instanceof SchemaSpace && $schemaSpace->table($logical) === $match[1]
            && isset($ownerComponents[$component])
            && $this->schema->applies($compiledSpace->getId(), $component));

        if (! $declared) {
            throw new InvalidArgumentException('Owned metric source is not a compiled foreign owner table in this space.');
        }
        $primary = [];

        if ($consistency === MessageReadConsistency::CurrentLocked) {
            foreach ($connection->getSchemaBuilder()->getIndexes($match[1]) as $index) {
                if ($index['primary'] === true) {
                    $primary = Values::strings($index['columns']);
                }
            }

            if ($primary === []) {
                throw new InvalidArgumentException('Current owned metrics require a deterministic primary key.');
            }
        }

        return $this->validatedOwnedCache[$cacheKey] = $primary;
    }

    /**
     * Current reads lock actual rows, never aggregate SQL. Memory is O(500 + channels).
     *
     * @param  list<string>  $keys
     * @param  list<string>  $selected
     * @param  callable(stdClass): void  $reduce
     */
    private function lockedChunks(Builder $base, array $keys, array $selected, callable $reduce, bool $aliasedKeys = false): void
    {
        $last = null;
        do {
            $query = clone $base;

            if ($last !== null) {
                $query->where(function (Builder $seek) use ($keys, $last): void {
                    foreach ($keys as $index => $key) {
                        $seek->orWhere(function (Builder $part) use ($keys, $last, $index, $key): void {
                            for ($previous = 0; $previous < $index; $previous++) {
                                $part->where($keys[$previous] ?? throw new LogicException('Missing seek key.'), $last[$previous] ?? throw new LogicException('Missing seek value.'));
                            }
                            $part->where($key, '>', $last[$index] ?? throw new LogicException('Missing seek value.'));
                        });
                    }
                });
            }
            foreach ($keys as $key) {
                $query->orderBy($key);
            }
            $rows = $query->select($selected)->limit(500)->sharedLock()->get();
            foreach ($rows as $row) {
                $reduce($row);
            }

            if ($rows->isNotEmpty()) {
                $tail = $rows->last();
                $last = [];
                foreach ($keys as $index => $key) {
                    $separator = strrpos($key, '.');
                    $column = $aliasedKeys ? 'owned_key_'.$index : ($separator === false ? $key : substr($key, $separator + 1));
                    $last[] = Values::string($tail->{$column});
                }
            }
        } while ($rows->count() === 500);
    }
}
