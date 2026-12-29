<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Read side of the forum subscription store: the subscriber's own subscription list
 * and the single-target lookup. Opens no transactions and performs no mutations. A
 * subscription is a per-viewer object, so every read is scoped to the acting member —
 * a member can only ever read their OWN subscriptions.
 */
#[Internal]
final readonly class ForumSubscriptionReadRepository
{
    public function __construct(private ChannelListingScope $channels, private ForumSettings $settings, private SpaceDefinitions $spaces) {}

    /** @return Collection<int, ForumSubscription> */
    public function forViewer(ActorRef $viewer): Collection
    {
        $subscriptions = $this->forMember($viewer);
        $space = SpaceId::from($this->settings->space);
        $strategy = IdStrategy::from($this->spaces->get($space)->idStrategyKey());
        // Polymorphic text may contain stale non-keys. Never send those to a typed UUID/bigint predicate.
        $ids = $subscriptions->filter(static fn (ForumSubscription $subscription): bool => $subscription->target_type === ForumSubscriptionTarget::Topic)
            ->map(static fn (ForumSubscription $subscription): string => (string) $subscription->target_id)
            ->filter(static fn (string $id): bool => match ($strategy) {
                IdStrategy::Uuid7 => Str::isUuid($id),
                IdStrategy::Ulid => Str::isUlid($id),
                IdStrategy::Bigint => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false,
            })->unique()->values()->all();

        if ($ids === []) {
            return $subscriptions->reject(static fn (ForumSubscription $subscription): bool => $subscription->target_type === ForumSubscriptionTarget::Topic)->values();
        }
        $topic = new ForumTopic;
        $visibleIds = [];

        // Keep each indexed lookup bounded, including on SQLite with its limit on bound parameters.
        foreach (array_chunk($ids, 500) as $chunk) {
            $topics = $topic->newQuery()->whereIn($topic->qualifyColumn('channel_id'), $chunk);
            $this->channels->constrain($topics->getQuery(), $space, $viewer, new ChannelReference($topic->getTable()));

            foreach ($topics->get([$topic->qualifyColumn('channel_id')]) as $visibleTopic) {
                $visibleIds[(string) $visibleTopic->channel_id] = true;
            }
        }

        return $subscriptions->filter(static fn (ForumSubscription $subscription): bool => $subscription->target_type !== ForumSubscriptionTarget::Topic
            || isset($visibleIds[(string) $subscription->target_id]))->values();
    }

    /**
     * The member's subscriptions, newest first — the list behind GET
     * /forum/subscriptions. Scoped to the member: a viewer never reads another's rows.
     *
     * @return Collection<int, ForumSubscription>
     */
    public function forMember(ActorRef $memberId): Collection
    {
        /** @var Collection<int, ForumSubscription> $subscriptions */
        $subscriptions = ForumSubscription::query()
            ->forMember($memberId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return $subscriptions;
    }

    /**
     * The single subscription a member holds on a target, or null when absent.
     */
    public function findForTarget(
        ActorRef $memberId,
        ForumSubscriptionTarget $targetType,
        string $targetId,
    ): ?ForumSubscription {
        return ForumSubscription::query()
            ->forTarget($memberId, $targetType, $targetId)
            ->first();
    }
}
