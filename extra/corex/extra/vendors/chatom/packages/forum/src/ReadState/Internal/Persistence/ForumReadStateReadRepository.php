<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageStreamCursor;
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use DateTimeZone;
use Packman\Attributes\Internal;

/**
 * Forum owns viewer watermarks and subscriptions. Core MessageStreamAggregates owns stream
 * counts and created-at/id ordinals; withheld/deleted rows never contribute. Page counts
 * and viewer state are batched, with no foreign model or table crossing this boundary.
 */
#[Internal]
final readonly class ForumReadStateReadRepository
{
    public function __construct(private ForumSettings $forumSettings, private MessageStreamAggregates $messages) {}

    /**
     * The 1-based ordinal of a message within its topic channel, or null when the
     * message is not a visible post of the channel (the caller turns that into a 422 — a
     * message_id not in the topic). Counts visible posts up to and including the target
     * by (created_at, id), the flat render order.
     */
    public function postNumberOf(string $channelId, string $messageId): ?int
    {
        $topic = new ForumTopic;

        if (! $topic->acceptsChatomKey($channelId) || ! $topic->acceptsChatomKey($messageId)) {
            return null;
        }

        return $this->messages->ordinal(SpaceId::from($this->forumSettings->space), ChannelId::from($channelId), MessageId::from($messageId));
    }

    public function latestPostNumber(string $channelId): int
    {
        return $this->latestPostNumbersFor([$channelId])[$channelId] ?? 0;
    }

    public function cursorAtPostNumber(string $channelId, int $postNumber): ?MessageStreamCursor
    {
        return $this->messages->cursorAtOrdinal(SpaceId::from($this->forumSettings->space), ChannelId::from($channelId), $postNumber);
    }

    /** @param list<string> $channelIds
     * @return array<string, int> */
    public function unreadCountsFor(ActorRef $memberId, array $channelIds): array
    {
        [, $unread] = $this->watermarksAndUnreadCountsFor($memberId, $channelIds);

        return $unread;
    }

    /**
     * Load both watermarks and unread counts for a topic page from a single topic_user_state read.
     *
     * @param  list<string>  $channelIds
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    public function watermarksAndUnreadCountsFor(ActorRef $memberId, array $channelIds): array
    {
        $normalized = $this->normalizeIds($channelIds);

        if ($normalized === [] || $memberId->id === '') {
            return [[], []];
        }

        $watermarks = [];
        $cursors = array_fill_keys($normalized, null);
        $rows = ForumTopicUserState::query()
            ->forMember($memberId)
            ->whereIn('channel_id', $normalized)
            ->get(['channel_id', 'last_seen_post_number', 'last_seen_message_id', 'last_seen_created_at']);

        foreach ($rows as $row) {
            $id = StoredValue::string($row->getAttribute('channel_id'));
            $watermarks[$id] = StoredValue::integer($row->getAttribute('last_seen_post_number'));
            $message = $row->getAttribute('last_seen_message_id');
            $createdAt = $row->getAttribute('last_seen_created_at');

            if ($message !== null && $createdAt !== null) {
                $cursors[$id] = new MessageStreamCursor(MessageId::from(StoredValue::string($message)), new DateTimeImmutable(StoredValue::string($createdAt), new DateTimeZone('UTC')));
            }
        }

        $unread = [];
        foreach (array_chunk($cursors, 500, preserve_keys: true) as $batch) {
            $unread += $this->messages->countsAfterCursors(SpaceId::from($this->forumSettings->space), $batch, $memberId);
        }

        return [$watermarks, $unread];
    }

    /**
     * @param list<string> $channelIds
     * @return array<string, int> */
    public function latestPostNumbersFor(array $channelIds): array
    {
        $counts = [];
        foreach (array_chunk($this->normalizeIds($channelIds), 500) as $batch) {
            $counts += $this->messages->counts(SpaceId::from($this->forumSettings->space), array_map(ChannelId::from(...), $batch));
        }

        return $counts;
    }

    /**
     * The viewer's watermark on EVERY topic on the page, in ONE batched query
     * (WHERE member_id = ? AND channel_id IN (...)) — the read-path generalisation with
     * no per-topic N+1. A channel absent from the map means the viewer has no state
     * (never opened the topic); the caller treats a missing watermark as 0 (all unread).
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, int> channel id => last_seen_post_number
     */
    public function watermarksFor(ActorRef $memberId, array $channelIds): array
    {
        $channelIds = $this->normalizeIds($channelIds);

        if ($channelIds === [] || $memberId->id === '') {
            return [];
        }

        $rows = ForumTopicUserState::query()
            ->forMember($memberId)
            ->whereIn('channel_id', $channelIds)
            ->get(['channel_id', 'last_seen_post_number']);

        $watermarks = [];

        foreach ($rows as $row) {
            $watermarks[StoredValue::string($row->getAttribute('channel_id'))] = StoredValue::integer($row->getAttribute('last_seen_post_number'));
        }

        return $watermarks;
    }

    /**
     * The channel ids the viewer has MUTED via a topic subscription, in ONE batched
     * query — a muted topic suppresses its unread indicator on the list. Keyed as a
     * set (channel id => true). Only topic-level mutes are consulted here; category/tag
     * mutes are resolved by the later notification-delivery slice.
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, bool> channel id => true
     */
    public function mutedTopicChannelIds(ActorRef $memberId, array $channelIds): array
    {
        $channelIds = $this->normalizeIds($channelIds);

        if ($channelIds === [] || $memberId->id === '') {
            return [];
        }

        $rows = ForumSubscription::query()
            ->forMember($memberId)
            ->where('target_type', ForumSubscriptionTarget::Topic->value)
            ->where('level', ForumSubscriptionLevel::Muted->value)
            ->whereIn('target_id', $channelIds)
            ->pluck('target_id');

        $muted = [];

        foreach ($rows as $channelId) {
            $muted[StoredValue::string($channelId)] = true;
        }

        return $muted;
    }

    /**
     * De-dupe and drop empty ids from a batch.
     *
     * @param  array<int, string>  $ids
     * @return array<int, string>
     */
    private function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            $ids,
            static fn (string $id): bool => $id !== '',
        )));
    }
}
