<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Persistence;

use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Data\OwnedTimestampReference;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Ranking\Internal\Data\TopicSignal;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\OwnedMessageMetric;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/** Forum owns candidates and scores; core owns activity, stream visibility and current reads. */
#[Internal]
final readonly class ForumRankingReadRepository
{
    public function __construct(
        private ForumSettings $settings,
        private ChannelListingScope $channels,
        private MessageReadLocks $locks,
        private MessageStreamAggregates $messages,
    ) {}

    /**
     * Nonlocking hint only; duplicate candidates are safe.
     *
     * @return list<ChannelId>
     */
    public function candidateChannels(int $limit, ?string $after = null): array
    {
        $table = (new ForumTopic)->getTable();
        // Explicit dirty marks include deleted channels for maintenance settlement.
        // Activity alone remains a live-channel candidate hint, owned by core.
        $query = ForumTopic::query()->orderBy('channel_id')->limit(min(500, max(1, $limit)));

        if ($after !== null) {
            $query->where('channel_id', '>', $after);
        }
        $query->where(function ($dirty) use ($table): void {
            $dirty->where('needs_rerank', true)->orWhere(function ($activity) use ($table): void {
                $this->channels->whereActivityAfter($activity->getQuery(), $this->space(),
                    new ChannelReference($table), new OwnedTimestampReference($table, 'score_updated_at'));
            });
        });

        return array_values($query->pluck('channel_id')->map(static fn ($id): ChannelId => ChannelId::from(StoredValue::string($id)))->all());
    }

    /**
     * Channel scope precedes every topic/score/message lock. Locked rows and channel snapshots
     * are current reads even inside an older MySQL consistent snapshot.
     *
     * @return Collection<int, ForumTopic>
     */
    public function lockDirtyChunk(int|MessageReadLockScope $limit): Collection
    {
        if (is_int($limit)) {
            $candidates = $this->candidateChannels($limit);

            if ($candidates === []) {
                return new Collection;
            }
            $scope = $this->locks->forMaintenanceTransaction($this->space(), $candidates);
        } else {
            $scope = $limit;
        }
        $topics = new Collection;
        $channels = [];
        foreach ($this->locks->channelSnapshots($scope) as $channel) {
            $this->locks->assertValid($scope, $this->space(), [$channel->id]);
            $channels[$channel->id->value] = $channel;
        }
        foreach ($this->locks->deletedChannels($scope, $this->space()) as $channel) {
            $channels[$channel->value] = null;
        }
        ksort($channels, SORT_STRING);

        if ($channels !== []) {
            $lockedTopics = ForumTopic::query()
                ->whereKey(array_keys($channels))
                ->orderBy('channel_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('channel_id');

            foreach ($channels as $id => $channel) {
                $topic = $lockedTopics->get($id);

                if ($topic instanceof ForumTopic && ($topic->needs_rerank || ($channel !== null && ($topic->score_updated_at === null
                    || ($channel->lastMessageAt !== null && $topic->score_updated_at->lt($channel->lastMessageAt)))))) {
                    $topics->push($topic);
                }
            }
        }

        return $topics;
    }

    /** @return list<string> Tombstone dispositions are not aggregate read authority. */
    public function deletedChannelIds(MessageReadLockScope $scope): array
    {
        return array_map(static fn (ChannelId $id): string => $id->value, $this->locks->deletedChannels($scope, $this->space()));
    }

    /**
     * @param  list<string>  $channelIds
     * @param  \Illuminate\Support\Collection<int, ForumTopic>|null  $loadedTopics
     * @return array<string, TopicSignal>
     */
    public function signalsFor(array $channelIds, ?MessageReadLockScope $scope = null, ?\Illuminate\Support\Collection $loadedTopics = null): array
    {
        $ids = array_map(ChannelId::from(...), array_values(array_unique($channelIds)));

        if ($ids === []) {
            return [];
        }
        $consistency = $scope instanceof MessageReadLockScope ? MessageReadConsistency::CurrentLocked : MessageReadConsistency::Snapshot;
        $stats = new ForumMessageVoteStat;
        $scores = $this->messages->sumOwnedMetric($stats->newQuery()->getQuery(), $this->space(), $ids,
            new OwnedMessageMetric($stats->getTable(), 'message_id', 'score'), $consistency, $scope);
        $counts = $this->messages->counts($this->space(), $ids, $consistency, $scope);
        $roots = [];
        $topicRows = $loadedTopics ?? ForumTopic::query()->whereIn('channel_id', array_map(static fn (ChannelId $id): string => $id->value, $ids))->get(['channel_id', 'first_message_id']);
        foreach ($topicRows as $topic) {
            if ($topic->first_message_id !== null) {
                $roots[] = new MessageReferenceId(ChannelId::from((string) $topic->channel_id), MessageId::from((string) $topic->first_message_id));
            }
        }
        $visibleRoots = $roots === [] ? [] : array_fill_keys(array_map(static fn (MessageId $id): string => $id->value,
            $this->messages->visibleIds($this->space(), $roots, $consistency, $scope)), true);
        $rootCounts = [];
        foreach ($roots as $root) {
            $rootCounts[$root->channel->value] = isset($visibleRoots[$root->message->value]) ? 1 : 0;
        }
        $signals = [];
        foreach ($ids as $id) {
            $signals[$id->value] = new TopicSignal($scores[$id->value] ?? 0, max(($counts[$id->value] ?? 0) - ($rootCounts[$id->value] ?? 0), 0));
        }

        return $signals;
    }

    /**
     * @param list<MessageReferenceId> $references
     * @return list<string> */
    public function visibleMessageIds(array $references, ?MessageReadLockScope $scope = null): array
    {
        if ($references === []) {
            return [];
        }

        return array_map(static fn (MessageId $id): string => $id->value, $this->messages->visibleIds($this->space(), $references,
            $scope instanceof MessageReadLockScope ? MessageReadConsistency::CurrentLocked : MessageReadConsistency::Snapshot, $scope));
    }

    private function space(): SpaceId
    {
        return SpaceId::from($this->settings->space);
    }
}
