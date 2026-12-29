<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * Read/store access to an actor's mentions (mentions inbox), resolved
 * space-aware: the concrete model and physical table come from the
 * space's model/table map. It opens no transactions and dispatches no events —
 * the write runs inside the send pipeline's surrounding transaction, so the
 * mention rows commit together with their message.
 */
#[Internal]
interface MentionRepository
{
    /**
     * Cursor-paginated mentions of an actor, newest first, each with its message
     * eager-loaded (no N+1). Scoped to actor_id = the actor, so a reader only ever
     * sees their own inbox, and to the channels it may view: $channelIds when given (the
     * HTTP layer's viewable set), else the channels where it holds an active seat and that
     * are not deleted, so a mention never shows a message of a channel it may not view.
     *
     * @param  Builder<ChannelMember>|list<string>|null  $channelIds
     * @return CursorPaginator<int, Mention>
     */
    public function forUser(
        ActorRef $userId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
        Builder|array|null $channelIds = null,
    ): CursorPaginator;

    /**
     * Persist the durable mention rows for a just-sent message: one row per
     * mentioned user. Idempotent on unique(message_id, actor_id) — a retried send
     * (same message) never duplicates a row — and a no-op for an empty target
     * list. Opens no transaction (the send pipeline already wraps it).
     *
     * @param  array<int, ActorRef>  $userIds
     */
    public function storeForMessage(string $messageId, array $userIds, ?string $space = null): void;
}
