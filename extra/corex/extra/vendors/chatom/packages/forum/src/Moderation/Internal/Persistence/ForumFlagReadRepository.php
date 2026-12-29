<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Data\MessageReference;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

/** Forum owns flags; core owns the viewer-aware correlated message visibility predicate. */
#[Internal]
final readonly class ForumFlagReadRepository
{
    public function __construct(
        private MessageListingScope $messages,
        private ForumSettings $forumSettings,
    ) {}

    /**
     * A single flag by id, or null when absent — the existence check behind resolve.
     */
    public function find(string $flagId): ?ForumFlag
    {
        $flag = new ForumFlag;

        return $flag->acceptsChatomKey($flagId) ? $flag->newQuery()->whereKey($flagId)->first() : null;
    }

    /**
     * The open queue of one visible topic. Its derived channel reference is Forum-owned;
     * core correlates both message and channel before flags are cursor-paginated.
     *
     * @return CursorPaginator<int, ForumFlag>
     */
    public function openQueue(string $channelId, ActorRef $viewer, ?string $cursor = null, int $limit = 50): CursorPaginator
    {
        $flag = new ForumFlag;
        $flagsTable = $flag->getTable();
        $keyName = $flag->getKeyName();

        $query = ForumFlag::query()
            ->select("{$flagsTable}.*");

        // The topic provides a typed channel reference; pushing open() inside the subquery lets MySQL/SQLite
        // use open_queue_idx before joining, while core's correlated predicate limits visibility.
        $source = ForumFlag::query()->select($flagsTable.'.*')
            ->open()
            ->crossJoinSub(ForumTopic::query()->select('channel_id')->whereKey($channelId), 'forum_flag_topic')
            ->addSelect('forum_flag_topic.channel_id')->toBase();
        $query->fromSub($source, $flagsTable);
        $this->messages->constrain($query->getQuery(), SpaceId::from($this->forumSettings->space), $viewer,
            new MessageReference($flagsTable, 'message_id', 'channel_id'));

        return $query
            ->orderByDesc("{$flagsTable}.created_at")
            ->orderByDesc("{$flagsTable}.{$keyName}")
            ->cursorPaginate(perPage: $limit, cursor: $cursor ?? '');
    }
}
