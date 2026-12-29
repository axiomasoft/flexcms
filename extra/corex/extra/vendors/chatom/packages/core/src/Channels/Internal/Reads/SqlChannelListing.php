<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Reads;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelListingPolicy;
use Chatom\Authorization\Internal\Services\ListingPredicate;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Data\OwnedTimestampReference;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use ReflectionMethod;

#[Internal]
final readonly class SqlChannelListing implements ChannelListingScope
{
    public function __construct(private ReadStorage $storage, private Container $app) {}

    public function constrain(Builder $ownedQuery, SpaceId $space, ActorRef $viewer, ChannelReference $reference): void
    {
        $this->storage->assertConnection($ownedQuery, $space);
        $core = $this->storage->query($space, 'channels', 'chatom_listing_channel')->selectRaw('1')
            ->whereColumn('chatom_listing_channel.id', $reference->tableAlias.'.'.$reference->column);
        $this->constrainChannels($core, $space, $viewer, 'chatom_listing_channel');
        $ownedQuery->whereExists($core);
    }

    /** Core uses its own channel query directly, without a correlated self-join. */
    public function constrainChannels(Builder $core, SpaceId $space, ActorRef $viewer, string $alias): void
    {
        $this->storage->assertConnection($core, $space);
        $policyClass = $this->storage->spaces->get($space)->policyFor('channel') ?? ChannelPolicy::class;
        $policy = Values::makeAs($this->app, $policyClass, ChannelPolicy::class);
        $adapter = $policy instanceof ChannelListingPolicy ? $policy
            : ($this->app->bound(ChannelListingPolicy::class) ? $this->app->make(ChannelListingPolicy::class) : null);

        if ($adapter === null && $this->viewDeclaringClass($policy::class) !== ChannelPolicy::class) {
            throw InvalidConfigurationException::forMessage('CHANNEL_LISTING_POLICY_REQUIRED: implement ChannelListingPolicy on the view policy or bind an equivalent adapter.');
        }
        $core->whereNull($alias.'.deleted_at');

        if ($adapter !== null) {
            ListingPredicate::apply($core, fn (Builder $query) => $adapter->constrain($query, $space, $viewer));

            return;
        }
        $seat = $this->storage->query($space, 'members', 'chatom_listing_seat')->selectRaw('1')
            ->whereColumn('chatom_listing_seat.channel_id', $alias.'.id')
            ->where('chatom_listing_seat.actor_type', $viewer->type)
            ->where('chatom_listing_seat.actor_id', $viewer->id)->whereNull('chatom_listing_seat.left_at');
        $core->whereExists($seat);
    }

    public function whereActivityAfter(Builder $ownedQuery, SpaceId $space, ChannelReference $channel, OwnedTimestampReference $lastScored): void
    {
        $this->storage->assertConnection($ownedQuery, $space);
        $timestamp = $lastScored->tableAlias.'.'.$lastScored->column;
        $core = $this->storage->query($space, 'channels', 'chatom_activity_channel')->selectRaw('1')
            ->whereColumn('chatom_activity_channel.id', $channel->tableAlias.'.'.$channel->column)
            ->whereNull('chatom_activity_channel.deleted_at')
            ->where(fn (Builder $query) => $query->whereNull($timestamp)
                ->orWhereColumn('chatom_activity_channel.last_message_at', '>', $timestamp));
        $ownedQuery->whereExists($core);
    }

    /** @param class-string $policyClass */
    private function viewDeclaringClass(string $policyClass): string
    {
        /** @var array<class-string, string> $cache */
        static $cache = [];

        return $cache[$policyClass] ??= new ReflectionMethod($policyClass, 'view')->class;
    }
}
