<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Contracts\ForumFeedReader;
use Chatom\Forum\Contracts\ForumTopicReader;
use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Data\ForumTopicView;
use Chatom\Forum\Data\ForumTopicViewerState;
use Chatom\Forum\Ranking\Internal\Enums\ForumFeedSort;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use DateTimeImmutable;
use Illuminate\Pagination\CursorPaginator;
use LogicException;
use Packman\Attributes\Internal;

/** One read path for HTTP adapters and independently resolved public ports. ORM stays inside Forum. */
#[Internal]
final readonly class ForumTopicReads implements ForumFeedReader, ForumTopicReader
{
    public function __construct(
        private ForumTopicReadRepository $topics,
        private ForumReadContext $context,
        private ChannelAccess $access,
        private ChannelSnapshotReader $channels,
        private ForumReadStateReadRepository $state,
        private ForumTopicWithheldPointers $pointers,
    ) {}

    public function bySlug(ForumTopicQuery $query): ?ForumTopicView
    {
        $topic = $this->visibleTopic($query);
        $topic?->loadMissing('tags');

        return $topic instanceof ForumTopic ? $this->views([$topic], $query->space, $query->viewer)[0] ?? null : (null);
    }

    public function paginate(ForumFeedQuery $query): Page
    {
        ['page' => $page, 'scope' => $scope] = $this->feedRows($query);

        return new Page($this->views(array_values($page->items()), $query->space, $query->viewer),
            $this->context->next($page->nextCursor()?->encode(), $scope));
    }

    /** HTTP retains its existing rich resource while sharing all access/filter/cursor decisions with the ports. */
    public function visibleTopic(ForumTopicQuery $query): ?ForumTopic
    {
        $this->context->validate($query->space);
        $topic = $this->topics->findBySlug($query->slug);

        if (! $topic instanceof ForumTopic || ! $this->access->view($query->space, ChannelId::from((string) $topic->channel_id), $query->viewer)) {
            return null;
        }

        return $topic;
    }

    /** @return array{page: CursorPaginator<int, ForumTopic>, scope: string} */
    public function feedRows(ForumFeedQuery $query): array
    {
        $this->context->validate($query->space, $query->limit);
        $category = $this->context->category($query->categorySlug, ForumTopicReadRepository::NO_MATCH);
        $tag = $this->context->tag($query->tagSlug, ForumTopicReadRepository::NO_MATCH);
        $scope = $this->context->scope($query->space, $query->viewer, 'forum-topics', [
            'category' => $category, 'tag' => $tag, 'sort' => $query->sort->value,
        ]);
        $cursor = $this->context->cursor($query->cursor, $scope);

        return ['page' => $this->topics->list($category, $tag, ForumFeedSort::from($query->sort->value),
            $cursor, $query->limit, $query->viewer), 'scope' => $scope];
    }

    /**
     * @param list<ForumTopic> $topics
     * @return list<ForumTopicView> */
    private function views(array $topics, SpaceId $space, ActorRef $viewer): array
    {
        if ($topics === []) {
            return [];
        }
        $ids = array_map(static fn (ForumTopic $topic): string => (string) $topic->channel_id, $topics);
        $channels = [];
        foreach ($this->channels->findMany($space, array_map(ChannelId::from(...), $ids)) as $channel) {
            $channels[$channel->id->value] = $channel;
        }
        $unread = $this->state->unreadCountsFor($viewer, $ids);
        $muted = $this->state->mutedTopicChannelIds($viewer, $ids);
        $masked = $this->pointers->forReference($topics, $viewer, $space);
        $views = [];
        foreach ($topics as $topic) {
            $id = (string) $topic->channel_id;
            $channel = $channels[$id] ?? null;

            if ($channel === null) {
                continue;
            }
            $count = $unread[$id] ?? 0;
            $isMuted = $muted[$id] ?? false;
            $pointer = static fn (int|string|null $value): ?MessageId => $value === null || in_array((string) $value, $masked[$id] ?? [], true)
                ? null : MessageId::from((string) $value);
            $views[] = new ForumTopicView(
                $channel->id, $topic->slug, $channel->title ?? '', $topic->forum_mode,
                $topic->category_id === null ? null : (string) $topic->category_id,
                array_values($topic->tags->map(static fn ($tag): string => (string) $tag->id)->all()),
                $pointer($topic->first_message_id), $pointer($topic->accepted_message_id), $topic->view_count,
                $topic->pinned_at?->toDateTimeImmutable(), $topic->closed_at?->toDateTimeImmutable(),
                DateTimeImmutable::createFromInterface($topic->created_at ?? throw new LogicException('Stored topic has no created timestamp.')), DateTimeImmutable::createFromInterface($topic->updated_at ?? throw new LogicException('Stored topic has no updated timestamp.')),
                new ForumTopicViewerState(! $isMuted && $count > 0, $isMuted ? 0 : $count, $isMuted),
            );
        }

        return $views;
    }
}
