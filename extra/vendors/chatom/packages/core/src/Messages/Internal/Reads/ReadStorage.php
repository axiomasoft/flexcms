<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use stdClass;

/** Owner-local queries, never returned by the public ports. */
#[Internal]
final readonly class ReadStorage
{
    public function __construct(public SpaceDefinitions $spaces, public SpaceTransactions $transactions) {}

    public function query(SpaceId $space, string $table, ?string $alias = null): Builder
    {
        $name = $this->spaces->get($space)->table($table);

        return $this->transactions->connection($space)->table($name.($alias === null ? '' : ' as '.$alias));
    }

    /**
     * A message must match its requested channel. Grouping by channel avoids repeating
     * predicates for the same pair. A null result means no valid pairs to query.
     *
     * @param  list<MessageReferenceId>  $references
     * @param  'requested_message'|'aggregate_message'  $alias
     * @return (Closure(Builder): void)|null
     */
    public function referenceFilter(SpaceId $space, array $references, string $alias): ?Closure
    {
        $strategy = $this->spaces->get($space)->idStrategyKey();
        $groups = [];
        foreach ($references as $reference) {
            $channel = $reference->channel->value;
            $id = $reference->message->value;
            if (KeyShape::accepts($strategy, $id) && KeyShape::accepts($strategy, $channel)) {
                $groups[$channel][$id] = KeyShape::bind($strategy, $id);
            }
        }

        if ($groups === []) {
            return null;
        }

        return static function (Builder $query) use ($groups, $alias, $strategy): void {
            foreach ($groups as $channel => $ids) {
                $query->orWhere(fn (Builder $group) => $group->where($alias.'.channel_id', KeyShape::bind($strategy, $channel))
                    ->whereIn($alias.'.id', array_values($ids)));
            }
        };
    }

    /**
     * Bind each distinct key in caller order. A noncanonical key is a miss on every engine.
     *
     * @param  list<ChannelId|MessageId>  $ids
     * @return list<int|string>
     */
    public static function bindings(string $strategy, array $ids): array
    {
        $keys = [];
        foreach ($ids as $id) {
            if (! isset($keys[$id->value]) && KeyShape::accepts($strategy, $id->value)) {
                $keys[$id->value] = KeyShape::bind($strategy, $id->value);
            }
        }

        return array_values($keys);
    }

    /**
     * Map queried snapshot rows back into caller key order.
     *
     * @template T of object
     *
     * @param  Collection<int|string, stdClass>  $rows
     * @param  list<int|string>  $keys
     * @param  Closure(array<string, mixed>): T  $map
     * @return list<T>
     */
    public static function orderedSnapshots(Collection $rows, array $keys, Closure $map): array
    {
        $snapshots = [];
        foreach ($keys as $key) {
            if (isset($rows[$key])) {
                $snapshots[] = $map(Values::record((array) $rows[$key]));
            }
        }

        return $snapshots;
    }

    public function assertConnection(Builder $query, SpaceId $space): void
    {
        if ($query->getConnection() !== $this->transactions->connection($space)) {
            throw new InvalidArgumentException('Read query must use the exact space connection.');
        }
    }
}
