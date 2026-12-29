<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\MessageListingPolicy;
use Chatom\Authorization\Internal\Services\ListingPredicate;
use Chatom\Authorization\Internal\Services\MemberAuthorizer;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Data\MessageReference;
use Chatom\Messages\Enums\MessageMatch;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Persistence\MessageHides;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlMessageListing implements MessageListingScope
{
    public function __construct(
        private ReadStorage $storage,
        private ChannelListingScope $channels,
        private Container $app,
        private ChannelTypeRegistry $types,
        private ?MessageHides $hides = null,
    ) {}

    /** @return list<string> */
    public static function streamStatuses(): array
    {
        /** @var list<string>|null $cached */
        static $cached = null;

        return $cached ??= array_values(array_map(
            static fn (MessageStatus $status): string => $status->value,
            array_filter(MessageStatus::cases(), static fn (MessageStatus $status): bool => ! $status->isHiddenFromStream()),
        ));
    }

    public function constrain(Builder $ownedQuery, SpaceId $space, ActorRef $viewer, MessageReference $reference, MessageMatch $match = MessageMatch::Visible): void
    {
        $core = $this->base($ownedQuery, $space, $reference);
        ($this->hides ?? $this->app->make(MessageHides::class))->constrain($core, $space, $viewer, 'chatom_visible_message.id');
        $this->channels->constrain($core, $space, $viewer, new ChannelReference('chatom_visible_message'));

        if ($match === MessageMatch::NotVisible) {
            $this->channels->constrain($ownedQuery, $space, $viewer, new ChannelReference($reference->ownerAlias, $reference->channelIdColumn));
        }
        $authorizer = Values::makeAs($this->app, Authorizer::class, Authorizer::class);
        $adapter = $authorizer instanceof MessageListingPolicy ? $authorizer
            : ($this->app->bound(MessageListingPolicy::class) ? $this->app->make(MessageListingPolicy::class) : null);

        if ($adapter === null && ! $authorizer instanceof MemberAuthorizer) {
            throw InvalidConfigurationException::forMessage('MESSAGE_LISTING_POLICY_REQUIRED: bind a moderator visibility adapter for the custom Authorizer.');
        }
        $core->where(function (Builder $visibility) use ($space, $viewer, $adapter): void {
            $visibility->whereIn('chatom_visible_message.status', self::streamStatuses())
                ->orWhere(function (Builder $moderated) use ($space, $viewer, $adapter): void {
                    if ($adapter !== null) {
                        ListingPredicate::apply($moderated, fn (Builder $query) => $adapter->constrain($query, $space, $viewer));

                        if ($moderated->wheres === []) {
                            $moderated->whereRaw('1 = 0');
                        }

                        return;
                    }
                    $seat = $this->storage->query($space, 'members', 'chatom_moderator')->selectRaw('1')
                        ->whereColumn('chatom_moderator.channel_id', 'chatom_visible_message.channel_id')
                        ->where('chatom_moderator.actor_type', $viewer->type)->where('chatom_moderator.actor_id', $viewer->id)
                        ->whereNull('chatom_moderator.left_at')
                        ->where(fn (Builder $mute) => $mute->whereNull('chatom_moderator.muted_until')->orWhere('chatom_moderator.muted_until', '<=', now()));
                    $channel = $this->storage->query($space, 'channels', 'chatom_grant_channel')->selectRaw('1')
                        ->whereColumn('chatom_grant_channel.id', 'chatom_visible_message.channel_id');
                    $channel->where(function (Builder $grants): void {
                        $grants->whereRaw('1 = 0');
                        foreach ($this->types->all() as $type => $definition) {
                            $roles = array_values(array_map(static fn (MemberRole $role): string => $role->value,
                                array_filter(MemberRole::cases(), static fn (MemberRole $role): bool => $definition->allows($role, ChannelAction::DeleteAnyMessage))));

                            if ($roles !== []) {
                                $grants->orWhere(fn (Builder $grant) => $grant->where('chatom_grant_channel.type', $type)->whereIn('chatom_moderator.channel_role', $roles));
                            }
                        }
                    });
                    $seat->whereExists($channel);
                    $moderated->whereExists($seat);
                });
        });
        $ownedQuery->whereExists($core, 'and', $match === MessageMatch::NotVisible);
    }

    public function constrainStream(Builder $ownedQuery, SpaceId $space, MessageReference $reference, MessageMatch $match = MessageMatch::Visible): void
    {
        $core = $this->base($ownedQuery, $space, $reference)->whereIn('chatom_visible_message.status', self::streamStatuses());
        $ownedQuery->whereExists($core, 'and', $match === MessageMatch::NotVisible);
    }

    private function base(Builder $ownedQuery, SpaceId $space, MessageReference $reference): Builder
    {
        $this->storage->assertConnection($ownedQuery, $space);

        return $this->storage->query($space, 'messages', 'chatom_visible_message')->selectRaw('1')
            ->whereColumn('chatom_visible_message.id', $reference->ownerAlias.'.'.$reference->messageIdColumn)
            ->whereColumn('chatom_visible_message.channel_id', $reference->ownerAlias.'.'.$reference->channelIdColumn)
            ->whereNull('chatom_visible_message.deleted_at');
    }
}
